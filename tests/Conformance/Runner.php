<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Http\Transport\Transport;
use AlsoAsked\Api\Internal\Operation\WebhookVerifier;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Tuning;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\SearchOptions;
use AlsoAsked\Api\Testing\WebhookSigner;

/**
 * Runs one conformance scenario against the SDK: in process on virtual time, or through the mock server.
 */
final class Runner
{
    private const SYNTHETIC = ['synthetic-1' => 1, 'synthetic-2' => 2];

    /** The keys of `expect` that a check reads (scenario.schema.json, `expect`). */
    private const EXPECT_KEYS = ['construct', 'steps', 'elapsed', 'realTime', 'distinctIdempotencyKeys', 'proxySawConnect'];

    /** The keys of a step's expectation that a check reads (scenario.schema.json, `outcome`). */
    private const OUTCOME_KEYS = ['value', 'meta', 'error', 'cancelled', 'secretsAbsent', 'stringFormsOmit'];

    private function __construct() {}

    /**
     * Runs a scenario on a fresh stack: an exception thrown in a Fiber has a trace of the Fiber's own frames, so the
     * forms checked for secrets (`print_r` and `var_dump` print a trace's arguments) don't walk the test runner's
     * objects.
     *
     * @return array{status: string, pass: list<string>, reason?: string, note?: string}
     */
    public static function run(string $id, ?string $case, bool $socket = false, ?MockServer $server = null, string $http = 'guzzle-curl'): array
    {
        $fiber = new \Fiber(static fn (): array => self::execute($id, $case, $socket, $server, $http));
        $fiber->start();

        return $fiber->getReturn();
    }

    /**
     * Runs one webhook vector of `webhooks/vectors/` through `Webhooks::verify()`, whether or not a scenario names it.
     * The manifest lists only the vectors PHP owes, all of which the raw body form runs.
     *
     * @return array{status: string, pass: list<string>, reason?: string}
     */
    public static function vector(string $name): array
    {
        $fiber = new \Fiber(static fn (): array => self::executeVector($name));
        $fiber->start();

        return $fiber->getReturn();
    }

    /**
     * @return array{status: string, pass: list<string>, reason?: string, note?: string}
     */
    private static function execute(string $id, ?string $case, bool $socket, ?MockServer $server, string $http): array
    {
        $scenario = Support::scenario($id, $case);
        $clockSpec = $scenario['clock'] ?? [];
        $start = Support::parseTime($clockSpec['start'] ?? '2026-12-01T12:00:00Z');
        $clock = new VirtualClock($start, (float) ($clockSpec['serverOffset'] ?? 0), $start, (float) ($clockSpec['sleepOverrun'] ?? 0));
        $pass = $socket ? 'socket' : 'in-process';
        $sessionId = null;
        $inapplicable = $socket ? HttpClients::inapplicable($http, $scenario) : null;
        if ($inapplicable !== null) {
            return ['status' => 'not-applicable', 'reason' => "{$http}: {$inapplicable}", 'pass' => []];
        }
        $unmet = $socket ? self::unmetRequirement($scenario, Support::caseRequires($id, $case), $http) : null;
        if ($unmet !== null) {
            return ['status' => 'not-applicable', 'reason' => "{$http}: {$unmet}", 'pass' => []];
        }
        if ($socket) {
            \assert($server !== null);
            $scale = \in_array('wire-only', $scenario['tags'], true) ? 1.0 : 0.01;
            $created = $server->createSession(['scenario' => $id, 'case' => $case, 'timeScale' => $scale]);
            $sessionId = $created['id'];
            $options = $scenario['client']['options'] ?? [];
            $raw = $options['baseUrl'] ?? null;
            if ($raw === null || \str_starts_with((string) $raw, '$mock')) {
                $options['baseUrl'] = $created['baseUrl'];
            } else {
                foreach ($created['placeholders'] as $placeholder => $value) {
                    $options['baseUrl'] = \str_replace($placeholder, $value, (string) $options['baseUrl']);
                }
            }
            $scenario['client']['options'] = $options;
            $scenario['client']['env'] = \array_map(
                static fn (mixed $value): mixed => \is_string($value) ? \str_replace(\array_keys($created['placeholders']), \array_values($created['placeholders']), $value) : $value,
                $scenario['client']['env'] ?? [],
            );
        }
        $expected = $scenario['expect'];
        $constructFailures = self::unknownExpectations($expected);
        if (isset($expected['construct'])) {
            $constructFailures = [...$constructFailures, ...self::construct($scenario, $expected['construct'])];
            if (($scenario['steps'] ?? []) === [] || isset($expected['construct']['error'])) {
                return Support::result($constructFailures, $socket ? $pass : 'in-process');
            }
        }

        $keys = new KeySeam($scenario['keys'] ?? null);
        $random = self::sequence($scenario['random'] ?? [0]);
        $limit = (float) ($scenario['client']['seams']['bodyInactivityLimit']['seconds'] ?? 30.0);
        $seams = new Seams($clock, $random, $keys->maker(), $limit);
        $scripted = null;
        $proxyEnv = [];
        if ($socket) {
            $proxyEnv = self::setProxyEnv($scenario['client']['env'] ?? []);
            \assert($server !== null);
            $server->request('DELETE', '/_mock/connects');
            $transport = HttpClients::transport($http, (string) ($scenario['client']['options']['httpClient'] ?? 'sdk'));
        } else {
            $baseUrl = self::baseUrl($scenario);
            $scripted = new ScriptedTransport($scenario, $clock, \rtrim((string) \parse_url($baseUrl, PHP_URL_PATH), '/'));
            $transport = ($scenario['client']['options']['httpClient'] ?? 'sdk') === 'marker-header' ? MarkerClients::transport($scripted) : $scripted;
        }
        $client = self::build($scenario, $transport, $seams);

        $steps = [];
        $cancels = [];
        foreach ($scenario['steps'] as $step) {
            if (isset($step['cancel'])) {
                $cancels[] = $step;
            }
        }
        $startedAt = $clock->monotonic();
        $realStarted = \microtime(true);
        foreach ($scenario['steps'] as $step) {
            if (isset($step['cancel'])) {
                continue;
            }
            $calls = $step['parallel'] ?? [$step];
            foreach ($calls as $call) {
                foreach ($cancels as $event) {
                    if ($event['cancel'] === $call['id']) {
                        $clock->cancelAt = (float) $event['at'];
                    }
                }
                $steps[$call['id']] = self::invoke($call, $client, $steps, $clock);
            }
        }
        $elapsed = $clock->monotonic() - $startedAt;
        self::restoreEnv($proxyEnv);
        $note = null;
        if ($socket && ($scenario['expect']['proxySawConnect'] ?? null) === 'record') {
            \assert($server !== null);
            $connects = $server->request('GET', '/_mock/connects')['connects'] ?? [];
            $note = 'HTTPS_PROXY '.($connects === [] ? 'was not used' : 'was used').' by '.$http;
        }
        $failures = $constructFailures;
        \array_push($failures, ...$keys->failures());
        $ceiling = $expected['realTime']['max'] ?? null;
        if ($ceiling !== null && \microtime(true) - $realStarted > $ceiling) {
            $failures[] = 'the call took '.\round(\microtime(true) - $realStarted, 2)." real seconds, over the {$ceiling} s ceiling";
        }
        if ($scripted !== null) {
            $names = $expected['distinctIdempotencyKeys'] ?? [];
            if ($names !== []) {
                $seen = [];
                foreach ($scripted->exchanges as $exchange) {
                    if (\in_array($exchange['id'], $names, true)) {
                        $seen[] = $exchange['key'] ?? null;
                    }
                }
                if (\count($seen) !== \count(\array_unique($seen))) {
                    $failures[] = 'Idempotency-Key values of '.\implode(', ', $names).' must all differ';
                }
            }
        }
        foreach ($expected['steps'] ?? [] as $stepId => $outcome) {
            \array_push($failures, ...self::checkOutcome($stepId, $steps[$stepId] ?? null, $outcome, $scenario));
        }
        if (isset($expected['elapsed'])) {
            $bounds = $expected['elapsed'];
            if (!(($bounds['min'] ?? 0) <= $elapsed && $elapsed <= ($bounds['max'] ?? INF))) {
                $failures[] = "elapsed {$elapsed} outside ".\json_encode($bounds);
            }
        }
        if ($scripted !== null && $cancels === []) {
            if ($scripted->remaining() > 0) {
                $failures[] = 'unconsumed exchanges: '.$scripted->remaining();
            }
            foreach ($scripted->exchanges as $exchange) {
                \array_push($failures, ...($exchange['failures'] ?? []));
            }
            foreach ($scripted->unexpected as $item) {
                $failures[] = "unexpected request {$item}";
            }
        }
        if ($sessionId !== null) {
            \assert($server !== null);
            $verdict = $server->verdict($sessionId);
            if (\is_file(\dirname(__DIR__, 2).'/build/debug')) {
                \fwrite(STDERR, \json_encode($verdict, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
            }
            \array_push($failures, ...($verdict['failures'] ?? []));
            if (($verdict['unconsumed'] ?? []) !== [] && !($cancels !== [] && \array_reduce($cancels, static fn (bool $all, array $event): bool => $all && $event['at'] <= 0, true))) {
                $failures[] = 'unconsumed '.\json_encode($verdict['unconsumed']);
            }
            $unchecked = \array_filter(
                $verdict['unchecked'] ?? [],
                static fn (string $item): bool => !\str_contains($item, 'the reset comes before it is read') && !\str_contains($item, '(checked in process)'),
            );
            if ($unchecked !== []) {
                $failures[] = 'unchecked '.\json_encode(\array_values($unchecked));
            }
        }
        $client->close();
        $result = $note === null ? Support::result($failures, $pass) : [...Support::result($failures, $pass), 'note' => $note];
        if ($scripted !== null && $failures === []) {
            $result['trace'] = self::trace($scripted->log, $startedAt, $elapsed, $steps);
        }

        return $result;
    }

    /**
     * The normalised trace of an in-process run (CONTRACT.md, "Runners"): the requests in order with their virtual
     * time, each step's outcome, and the total virtual time.
     *
     * @param list<array{request: string, at: float, origin: null|float}> $log
     * @param array<string, mixed> $steps
     *
     * @return array<string, mixed>
     */
    private static function trace(array $log, float $startedAt, float $elapsed, array $steps): array
    {
        $outcomes = [];
        foreach ($steps as $id => $outcome) {
            if (!$outcome instanceof \Throwable) {
                $outcomes[$id] = ['ok' => true];

                continue;
            }
            if ($outcome instanceof Cancelled) {
                $outcomes[$id] = ['cancelled' => true];

                continue;
            }
            $error = Normaliser::error($outcome);
            $outcomes[$id] = ['error' => $error['class'], 'retryable' => $error['retryable'] ?? null, 'attempts' => $error['attempts'] ?? null];
        }

        return [
            'elapsed' => \round($elapsed, 2),
            'requests' => \array_map(static fn (array $entry): array => ['request' => $entry['request'], 'at' => \round($entry['at'] - ($entry['origin'] ?? $startedAt), 2)], $log),
            'steps' => $outcomes,
        ];
    }

    /**
     * @return array{status: string, pass: list<string>, reason?: string}
     */
    private static function executeVector(string $name): array
    {
        $vector = Support::vector($name);
        $expect = $vector['expect'];

        try {
            $actual = self::verifyVector($vector);
        } catch (\Throwable $error) {
            $actual = $error;
        }
        if (isset($expect['event'])) {
            $failures = $actual instanceof \Throwable
                ? ['event: unexpected '.$actual::class.': '.$actual->getMessage()]
                : Normaliser::missing($actual, $expect['event'], 'event');
        } else {
            $scenario = ['client' => [], 'steps' => [['args' => ['vector' => $name]]]];
            $failures = self::checkOutcome('vector', $actual, ['error' => $expect['error']], $scenario);
        }

        return Support::result($failures, 'in-process');
    }

    /**
     * Set the proxy variables of a scenario's client, which the HTTP stacks read when they are built: Guzzle from the
     * process environment, Symfony from `$_SERVER`. It returns what to restore.
     *
     * @param array<string, mixed> $env
     *
     * @return array<string, null|string>
     */
    private static function setProxyEnv(array $env): array
    {
        $previous = [];
        foreach ($env as $name => $value) {
            if (!\is_string($value) || !\str_contains($name, 'PROXY')) {
                continue;
            }
            $current = \getenv($name);
            $previous[$name] = $current === false ? null : $current;
            \putenv("{$name}={$value}");
            $_SERVER[$name] = $value;
        }

        return $previous;
    }

    /**
     * @param array<string, null|string> $previous
     */
    private static function restoreEnv(array $previous): void
    {
        foreach ($previous as $name => $value) {
            \putenv($value === null ? $name : "{$name}={$value}");
            if ($value === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $value;
            }
        }
    }

    /**
     * The first runtime condition, of the scenario's and then the case's, that this HTTP stack doesn't meet. Symfony's
     * curl client resends a GET, HEAD, OPTIONS, TRACE or QUERY request itself, up to twice, when the connection resets
     * before any response bytes (CurlResponse::perform), so the server sees more requests than the SDK made attempts;
     * it doesn't resend a POST. Every other condition (a raw Retry-After text, no followed redirect from a default
     * client) holds on every PHP stack, and a condition this runner doesn't know runs the scenario.
     *
     * @param array<string, mixed> $scenario
     */
    private static function unmetRequirement(array $scenario, ?string $caseRequires, string $http): ?string
    {
        $symfony = \in_array($http, ['symfony-curl', 'symfony-psr18'], true);
        foreach ([$scenario['requires'] ?? null, $caseRequires] as $requires) {
            if ($symfony && \is_string($requires) && \str_contains($requires, 'resend a request') && self::resetsAnIdempotentRequest($scenario)) {
                return $requires;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $scenario
     */
    private static function resetsAnIdempotentRequest(array $scenario): bool
    {
        foreach ($scenario['exchanges'] ?? [] as $exchange) {
            $fault = $exchange['reply']['fault'] ?? null;
            if (\is_string($fault) && \str_starts_with($fault, 'reset') && \in_array($exchange['request']['method'] ?? '', ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $scenario
     */
    private static function baseUrl(array $scenario): string
    {
        $client = $scenario['client'] ?? [];
        $envBase = ($client['env']['ALSOASKED_BASE_URL'] ?? '') === '' ? null : $client['env']['ALSOASKED_BASE_URL'];
        $raw = (string) ($client['options']['baseUrl'] ?? $envBase ?? 'http://127.0.0.1/v1.1');

        return \str_replace(
            ['$mockBaseUrl', '$mockSessionUrl', '$closedPortBaseUrl'],
            ['http://127.0.0.1/s/inprocess/v1.1', 'http://127.0.0.1/s/inprocess', 'http://127.0.0.1:1/v1.1'],
            $raw,
        );
    }

    /**
     * @param array<string, mixed> $scenario
     */
    private static function build(array $scenario, Transport $transport, Seams $seams): AlsoAskedClient
    {
        $client = $scenario['client'] ?? [];
        $options = $client['options'] ?? [];
        $baseUrl = self::baseUrl($scenario);
        if (($client['construct'] ?? null) === 'fromEnv' && !isset($options['baseUrl']) && !isset($client['env']['ALSOASKED_BASE_URL'])) {
            $baseUrl = null;
        }
        if (($client['options']['baseUrl'] ?? null) === null && !isset($client['env']['ALSOASKED_BASE_URL']) && ($client['construct'] ?? null) !== 'fromEnv') {
            $baseUrl = 'http://127.0.0.1/v1.1';
        }
        $config = new Config(
            Support::apiKey($scenario),
            isset($options['environment']) ? Environment::from($options['environment']) : null,
            $baseUrl,
            new Tuning(
                isset($options['requestTimeout']) ? (float) $options['requestTimeout']['seconds'] : null,
                (int) ($options['maxRetries'] ?? 2),
                (float) ($options['maxRetryWait']['seconds'] ?? 60.0),
                $options['userAgentSuffix'] ?? null,
            ),
        );

        return ClientFactory::create($config, $transport, $seams);
    }

    /**
     * @param array<string, mixed> $scenario
     * @param array<string, mixed> $expected
     *
     * @return list<string>
     */
    private static function construct(
        #[\SensitiveParameter]
        array $scenario,
        #[\SensitiveParameter]
        array $expected,
    ): array {
        $client = $scenario['client'] ?? [];
        $options = $client['options'] ?? [];
        $key = Support::apiKey($scenario);
        $baseUrl = isset($options['baseUrl']) ? self::replaceMock((string) $options['baseUrl']) : null;
        $arguments = [
            'environment' => isset($options['environment']) ? Environment::tryFrom((string) $options['environment']) : null,
            'baseUrl' => $baseUrl,
            'requestTimeout' => isset($options['requestTimeout']) ? (float) $options['requestTimeout']['seconds'] : null,
            'maxRetries' => (int) ($options['maxRetries'] ?? 2),
            'maxRetryWait' => (float) ($options['maxRetryWait']['seconds'] ?? 60.0),
            'userAgentSuffix' => $options['userAgentSuffix'] ?? null,
        ];

        try {
            if (($client['construct'] ?? null) === 'fromEnv') {
                $previous = [\getenv('ALSOASKED_API_KEY'), \getenv('ALSOASKED_BASE_URL')];
                \putenv('ALSOASKED_API_KEY='.$key);
                $envBase = $client['env']['ALSOASKED_BASE_URL'] ?? null;
                \putenv($envBase !== null ? 'ALSOASKED_BASE_URL='.self::replaceMock((string) $envBase) : 'ALSOASKED_BASE_URL');

                try {
                    $built = AlsoAskedClient::fromEnv(...$arguments);
                } finally {
                    \putenv($previous[0] === false ? 'ALSOASKED_API_KEY' : 'ALSOASKED_API_KEY='.$previous[0]);
                    \putenv($previous[1] === false ? 'ALSOASKED_BASE_URL' : 'ALSOASKED_BASE_URL='.$previous[1]);
                }
            } else {
                $built = new AlsoAskedClient($key, ...$arguments);
            }
        } catch (\Throwable $error) {
            if (!isset($expected['error'])) {
                return ["c1: unexpected construction error {$error->getMessage()}"];
            }

            return self::checkOutcome('c1', $error, $expected, $scenario);
        }
        if (isset($expected['error'])) {
            return ['c1: error expected, construction succeeded'];
        }
        $value = ['environment' => $built->environment()?->value, 'baseUrl' => $built->__debugInfo()['baseUrl'], 'defaults' => Defaults::dump()];
        $failures = Normaliser::missing($value, $expected['value'], 'c1');
        if (($expected['secretsAbsent'] ?? false) && $key !== '') {
            $leak = Forms::leak($built, self::secrets($scenario));
            if ($leak !== null) {
                $failures[] = "c1: secretsAbsent: a secret appears in the client's {$leak}";
            }
        }

        return $failures;
    }

    /**
     * The keys of an expectation that no check reads: a runner fails on an unknown field (CONTRACT.md, "Runners").
     *
     * @param array<string, mixed> $expect
     *
     * @return list<string>
     */
    private static function unknownExpectations(array $expect): array
    {
        $failures = [];
        foreach (\array_diff(\array_keys($expect), self::EXPECT_KEYS) as $key) {
            $failures[] = "unknown expectation expect.{$key}";
        }
        foreach ($expect['steps'] ?? [] as $stepId => $outcome) {
            foreach (\array_diff(\array_keys($outcome), self::OUTCOME_KEYS) as $key) {
                $failures[] = "unknown expectation {$stepId}.{$key}";
            }
        }

        return $failures;
    }

    /**
     * The secrets a scenario must keep out of its errors and values: the API key and the signing key of each webhook
     * vector its steps run; `Forms` matches each as given and trimmed.
     *
     * @param array<string, mixed> $scenario
     *
     * @return list<string>
     */
    private static function secrets(array $scenario): array
    {
        $secrets = [Support::apiKey($scenario)];
        $steps = [];
        foreach ($scenario['steps'] ?? [] as $step) {
            \array_push($steps, ...($step['parallel'] ?? [$step]));
        }
        foreach ($steps as $step) {
            $name = $step['args']['vector'] ?? null;
            if (\is_string($name)) {
                $secrets[] = self::vectorKey(Support::vector($name));
            }
        }

        return \array_values(\array_filter($secrets, static fn (string $secret): bool => \trim($secret) !== ''));
    }

    private static function replaceMock(string $value): string
    {
        return \str_replace(
            ['$mockBaseUrl', '$mockSessionUrl', '$closedPortBaseUrl'],
            ['http://127.0.0.1/s/inprocess/v1.1', 'http://127.0.0.1/s/inprocess', 'http://127.0.0.1:1/v1.1'],
            $value,
        );
    }

    /**
     * @param array<string, mixed> $call
     * @param array<string, mixed> $steps
     */
    private static function invoke(array $call, AlsoAskedClient $client, array $steps, VirtualClock $clock): mixed
    {
        if (!isset($call['call'])) {
            return null;
        }

        try {
            return self::dispatch($client, $call['call'], self::pointInTime(self::resolve($call['args'] ?? [], $steps), $clock));
        } catch (Cancelled $cancelled) {
            return $cancelled;
        } catch (\Throwable $error) {
            return $error;
        }
    }

    /**
     * The `deadline` argument as the point in time the option takes: the virtual clock's now plus the scenario's
     * duration (CONTRACT.md, "Scenario sources"). A value that isn't a finite non-negative number stays as it is, for
     * the scenarios that pass the option an invalid number.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private static function pointInTime(array $args, VirtualClock $clock): array
    {
        $seconds = $args['deadline'] ?? null;
        if ((\is_int($seconds) || \is_float($seconds)) && \is_finite($seconds) && $seconds >= 0) {
            $args['deadline'] = new \DateTimeImmutable('@'.\sprintf('%.6F', $clock->now() + $seconds));
        }

        return $args;
    }

    /**
     * @param array<string, mixed> $args
     */
    private static function dispatch(AlsoAskedClient $client, string $call, array $args): mixed
    {
        $options = null;
        $coordinates = isset($args['coordinates']) ? new Coordinates((float) $args['coordinates']['latitude'], (float) $args['coordinates']['longitude']) : null;
        if (\array_intersect_key($args, \array_flip(['language', 'region', 'depth', 'fresh', 'notifyWebhooks', 'coordinates', 'idempotencyKey'])) !== []) {
            $options = new SearchOptions(
                $args['language'] ?? null,
                $args['region'] ?? null,
                $args['depth'] ?? null,
                $args['fresh'] ?? null,
                $args['notifyWebhooks'] ?? null,
                $coordinates,
                $args['idempotencyKey'] ?? null,
            );
        }

        return match ($call) {
            'op.getAccount' => $client->getAccount(deadline: $args['deadline'] ?? null),
            'op.getSearch' => $client->getSearch($args['searchId'], deadline: $args['deadline'] ?? null),
            'op.deleteSearch' => $client->deleteSearch($args['searchId'], deadline: $args['deadline'] ?? null),
            'op.listSearches' => $client->listSearches($args['page'] ?? null, $args['count'] ?? null, $args['deadline'] ?? null),
            'op.performSearch' => $client->performSearch($args['terms'], $options, $args['waitTimeout'] ?? null, $args['deadline'] ?? null),
            'op.startSearch' => $client->startSearch($args['terms'], $options, $args['deadline'] ?? null),
            'helper.waitForSearch' => $client->waitForSearch($args['searchId'], $args['waitTimeout'] ?? null, $args['deadline'] ?? null),
            'helper.iterateSearches' => \iterator_to_array($client->iterateSearches($args['page'] ?? null, $args['count'] ?? null, $args['deadline'] ?? null), false),
            'helper.newIdempotencyKey' => $client->newIdempotencyKey(),
            'helper.verifyWebhook' => self::verifyVector(Support::vector($args['vector'])),
            'helper.signWebhookForTesting' => self::signVector(Support::vector($args['vector'])),
            default => throw new \LogicException("unknown call {$call}"),
        };
    }

    /**
     * @param array<string, mixed> $vector
     */
    private static function vectorKey(array $vector): string
    {
        $key = $vector['signingKey'];
        if (\is_array($key)) {
            $key = $key['key'];
            if (isset(self::SYNTHETIC[$key])) {
                $key = Support::syntheticKey(self::SYNTHETIC[$key]);
            }
        }

        return (string) $key;
    }

    /**
     * @param array<string, mixed> $vector
     */
    private static function verifyVector(
        #[\SensitiveParameter]
        array $vector,
    ): mixed {
        $headers = [];
        foreach ($vector['headers'] as [$name, $value]) {
            if (isset($headers[$name])) {
                $headers[$name] = [...(array) $headers[$name], $value];
            } else {
                $headers[$name] = $value;
            }
        }

        return Normaliser::value(WebhookVerifier::verify((string) \base64_decode($vector['body']['base64'], true), $headers, self::vectorKey($vector), (float) $vector['now']));
    }

    /**
     * @param array<string, mixed> $vector
     *
     * @return array<string, string>
     */
    private static function signVector(
        #[\SensitiveParameter]
        array $vector,
    ): array {
        $timestamp = $vector['signedWith']['timestamp'] ?? $vector['now'];

        return WebhookSigner::sign((string) \base64_decode($vector['body']['base64'], true), self::vectorKey($vector), (int) $timestamp);
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<string, mixed> $steps
     *
     * @return array<array-key, mixed>
     */
    private static function resolve(array $value, array $steps): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::resolveOne($item, $steps);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $steps
     */
    private static function resolveOne(mixed $item, array $steps): mixed
    {
        if (!\is_array($item)) {
            return $item;
        }
        if (isset($item['$ref'])) {
            $parts = \explode('.', (string) $item['$ref']);
            $current = $steps[$parts[0]] ?? null;
            foreach (\array_slice($parts, 1) as $part) {
                if ($part === 'error') {
                    continue;
                }
                $current = \is_array($current) ? ($current[$part] ?? null) : (\is_object($current) ? (\get_object_vars($current)[$part] ?? null) : null);
            }

            return $current;
        }
        if (isset($item['$number'])) {
            return ['NaN' => NAN, 'Infinity' => INF, '-Infinity' => -INF][$item['$number']];
        }
        if (\array_key_exists('seconds', $item) && \count($item) === 1) {
            return $item['seconds'];
        }

        return self::resolve($item, $steps);
    }

    /**
     * @param array<string, mixed> $scenario
     * @param array<string, mixed> $expected
     *
     * @return list<string>
     */
    private static function checkOutcome(string $stepId, mixed $actual, array $expected, array $scenario): array
    {
        $failures = [];
        if (isset($expected['error'])) {
            $want = $expected['error'];
            if (!$actual instanceof \Throwable) {
                return ["{$stepId}: expected error {$want['class']}, got ".\get_debug_type($actual)];
            }
            $error = Normaliser::error($actual);
            if (($error['class'] ?? null) !== $want['class']) {
                $failures[] = "{$stepId}: error {$error['class']} != {$want['class']}";
            }
            foreach ($want as $key => $value) {
                if (\in_array($key, ['class', 'messageContains', 'messageNotContains', 'present', 'absent', 'fields', 'secretsAbsent'], true)) {
                    continue;
                }
                if ($key === 'bodyExcerptLength') {
                    $length = \preg_match_all('/./su', (string) ($error['bodyExcerpt'] ?? ''));
                    if ($length !== $value) {
                        $failures[] = "{$stepId}: bodyExcerptLength {$length} != {$value}";
                    }

                    continue;
                }
                if ($key === 'argument') {
                    $text = \is_array($value) ? ($value['pattern'] ?? '') : Support::fill((string) $value, $scenario);
                    $ok = \is_array($value) ? \preg_match('~'.\str_replace('~', '\~', $text).'~', (string) ($error['argument'] ?? '')) === 1 : ($error['argument'] ?? null) === $text;
                    if (!$ok) {
                        $failures[] = "{$stepId}: argument ".\json_encode($error['argument'] ?? null).' != '.\json_encode($value);
                    }

                    continue;
                }
                if (!Normaliser::match($error[$key] ?? null, $value)) {
                    $failures[] = "{$stepId}: {$key} ".\json_encode($error[$key] ?? null).' != '.\json_encode($value);
                }
            }
            foreach ($want['present'] ?? [] as $name) {
                if (($error[$name] ?? null) === null) {
                    $failures[] = "{$stepId}: present {$name} missing";
                }
            }
            foreach ($want['absent'] ?? [] as $name) {
                if (($error[$name] ?? null) !== null) {
                    $failures[] = "{$stepId}: absent {$name} present";
                }
            }
            $message = (string) $error['message'];
            foreach ($want['messageContains'] ?? [] as $text) {
                if (!\str_contains($message, Support::fill($text, $scenario))) {
                    $failures[] = "{$stepId}: message lacks ".Support::fill($text, $scenario);
                }
            }
            foreach ($want['messageNotContains'] ?? [] as $text) {
                if (\str_contains($message, Support::fill($text, $scenario))) {
                    $failures[] = "{$stepId}: message contains {$text}";
                }
            }
            foreach (self::repeated($message) as $sentence) {
                $failures[] = "{$stepId}: message repeats {$sentence}";
            }
            $leak = ($want['secretsAbsent'] ?? false) === true ? Forms::leak($actual, self::secrets($scenario)) : null;
            if ($leak !== null) {
                $failures[] = "{$stepId}: secretsAbsent: a secret appears in {$leak}";
            }
            foreach ($want['fields'] ?? [] as $name => $value) {
                if (!Normaliser::match($error[$name] ?? null, $value)) {
                    $failures[] = "{$stepId}: fields {$name} mismatch";
                }
            }

            return $failures;
        }
        if (isset($expected['cancelled'])) {
            return $actual instanceof Cancelled ? [] : ["{$stepId}: expected cancellation, got ".\get_debug_type($actual)];
        }
        if ($actual instanceof \Throwable) {
            return ["{$stepId}: unexpected ".$actual::class.': '.$actual->getMessage()];
        }
        if (isset($expected['meta'])) {
            $meta = $actual instanceof ResponseMeta ? $actual : (\is_object($actual) && \property_exists($actual, 'meta') ? $actual->meta : null);
            if ($meta === null) {
                $failures[] = "{$stepId}: meta missing";
            } else {
                $normalised = Normaliser::value($meta);
                foreach ($expected['meta']['present'] ?? [] as $name) {
                    if (($normalised[$name] ?? null) === null) {
                        $failures[] = "{$stepId}: meta.{$name} missing";
                    }
                }
                foreach ($expected['meta']['absent'] ?? [] as $name) {
                    $value = $normalised[$name] ?? null;
                    if ($name === 'replayed' && $value === false) {
                        continue;
                    }
                    if ($value !== null) {
                        $failures[] = "{$stepId}: meta.{$name} present";
                    }
                }
                foreach ($expected['meta'] as $name => $value) {
                    if (!\in_array($name, ['present', 'absent'], true) && !Normaliser::match($normalised[$name] ?? null, $value)) {
                        $failures[] = "{$stepId}: meta.{$name} mismatch";
                    }
                }
            }
        }
        if (isset($expected['value'])) {
            \array_push($failures, ...Normaliser::missing(Normaliser::value($actual), $expected['value'], $stepId));
        }
        if (($expected['secretsAbsent'] ?? false) && \is_object($actual)) {
            $leak = Forms::leak($actual, self::secrets($scenario));
            if ($leak !== null) {
                $failures[] = "{$stepId}: secretsAbsent: a secret appears in {$leak}";
            }
        }
        if (($expected['stringFormsOmit'] ?? []) !== []) {
            \array_push($failures, ...self::omitted($stepId, $actual, $expected['stringFormsOmit']));
        }

        return $failures;
    }

    /**
     * The fields of a value whose values show in its string and debug forms (`(string)`, `print_r`, `var_dump`).
     *
     * @param list<string> $names concept field names
     *
     * @return list<string>
     */
    private static function omitted(string $stepId, mixed $actual, array $names): array
    {
        if (!\is_object($actual)) {
            return ["{$stepId}: stringFormsOmit needs a value that is an object"];
        }
        $fields = Normaliser::value($actual);
        $failures = [];
        foreach ($names as $name) {
            $value = $fields[$name] ?? null;
            if (!\is_string($value) || $value === '') {
                $failures[] = "{$stepId}: stringFormsOmit names {$name}, which the value has no text for";

                continue;
            }
            $form = Forms::showing(Forms::of($actual), $value);
            if ($form !== null) {
                $failures[] = "{$stepId}: stringFormsOmit {$name} appears in {$form}";
            }
        }

        return $failures;
    }

    /**
     * @return list<string>
     */
    private static function repeated(string $message): array
    {
        $sentences = \preg_split('/(?<=[.!?])\s+/', $message, -1, PREG_SPLIT_NO_EMPTY);
        $counts = \array_count_values(\array_map('trim', $sentences === false ? [] : $sentences));

        return \array_keys(\array_filter($counts, static fn (int $count): bool => $count > 1));
    }

    /**
     * @param list<mixed> $values
     *
     * @return \Closure(): float
     */
    private static function sequence(array $values): \Closure
    {
        $index = 0;

        return static function () use (&$index, $values): float {
            $value = $values[\min($index, \count($values) - 1)];
            ++$index;

            return (float) $value;
        };
    }
}
