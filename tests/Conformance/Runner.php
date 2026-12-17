<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Operation\WebhookVerifier;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\SearchOptions;
use AlsoAsked\Api\Testing\WebhookSigner;

/**
 * Drives one conformance scenario against the SDK and records the raw observation the central checker reads: in
 * process on virtual time, or through the mock server.
 */
final class Runner
{
    private const SYNTHETIC = ['synthetic-1' => 1, 'synthetic-2' => 2];

    /** The arguments each concept accepts (CONTRACT.md, "Construction, arguments and forms"). */
    private const STEP_ARGUMENTS = [
        'op.getAccount' => ['deadline', 'requestTimeout', 'maxRetries', 'maxRetryWait'],
        'op.listSearches' => ['page', 'count', 'deadline', 'requestTimeout', 'maxRetries', 'maxRetryWait'],
        'op.getSearch' => ['searchId', 'deadline', 'requestTimeout', 'maxRetries', 'maxRetryWait'],
        'op.deleteSearch' => ['searchId', 'deadline', 'requestTimeout', 'maxRetries', 'maxRetryWait'],
        'op.performSearch' => ['terms', 'language', 'region', 'depth', 'fresh', 'notifyWebhooks', 'coordinates', 'idempotencyKey', 'waitTimeout', 'deadline', 'requestTimeout', 'maxRetries', 'maxRetryWait'],
        'op.startSearch' => ['terms', 'language', 'region', 'depth', 'fresh', 'notifyWebhooks', 'coordinates', 'idempotencyKey', 'deadline', 'requestTimeout', 'maxRetries', 'maxRetryWait'],
        'helper.waitForSearch' => ['searchId', 'waitTimeout', 'deadline', 'requestTimeout', 'maxRetries', 'maxRetryWait'],
        'helper.iterateSearches' => ['page', 'count', 'deadline', 'requestTimeout', 'maxRetries', 'maxRetryWait'],
        'helper.newIdempotencyKey' => [],
        'helper.sampleWebhookBody' => [],
        'helper.verifyWebhook' => ['vector'],
        'helper.verifyWebhook.request' => ['vector'],
        'helper.signWebhookForTesting' => ['vector'],
    ];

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
        $leftOut = self::leftOut($id, $case, $socket, $http);
        if ($leftOut !== null) {
            return $leftOut;
        }
        $result = Checker::result(self::key($id, $case), self::observe($id, $case, $socket, $server, $http));
        if ($socket && isset($result['note']) && \is_string($result['note'])) {
            $result['note'] .= " by {$http}";
        }

        return $result;
    }

    /**
     * Runs one scenario (and case) and returns its raw observation.
     *
     * @return array<string, mixed>
     */
    public static function observe(string $id, ?string $case, bool $socket = false, ?MockServer $server = null, string $http = 'guzzle-curl'): array
    {
        $fiber = new \Fiber(static fn (): array => self::observeScenario($id, $case, $socket, $server, $http));
        $fiber->start();

        return $fiber->getReturn();
    }

    /**
     * The result of a socket pass this stack or runtime leaves out, or null when the scenario runs.
     *
     * @return null|array{status: string, pass: list<string>, reason?: string, note?: string}
     */
    public static function leftOut(string $id, ?string $case, bool $socket, string $http): ?array
    {
        if (!$socket) {
            return null;
        }
        $scenario = Support::scenario($id, $case);
        $inapplicable = HttpClients::inapplicable($http, $scenario);
        if ($inapplicable !== null) {
            return ['status' => 'not-applicable', 'reason' => "{$http}: {$inapplicable}", 'pass' => []];
        }
        $unmet = self::unmetRequirement($scenario, Support::caseRequires($id, $case), $http);
        if ($unmet === null) {
            return null;
        }
        // A runtime condition leaves out only the pass it affects, the socket pass (contract/requires.json):
        // the whole result of a wire-only scenario, and otherwise only this pass beside the in-process one.
        $reason = "{$http}: {$unmet}";

        return \in_array('wire-only', $scenario['tags'], true)
            ? ['status' => 'not-applicable', 'reason' => $reason, 'pass' => []]
            : ['status' => 'passed', 'pass' => [], 'notApplicable' => ['socket' => $reason]];
    }

    /**
     * Runs one webhook vector of `webhooks/vectors/` through `Webhooks::verify()`, whether or not a scenario names it.
     * The manifest lists only the vectors PHP owes, all of which the raw body form runs.
     *
     * @return array{status: string, pass: list<string>, reason?: string}
     */
    public static function vector(string $name): array
    {
        return Checker::resultForVector($name, self::observeVector($name));
    }

    /**
     * Runs one webhook vector and returns its raw observation.
     *
     * @return array<string, mixed>
     */
    public static function observeVector(string $name): array
    {
        $fiber = new \Fiber(static fn (): array => self::observeVectorRaw($name));
        $fiber->start();

        return $fiber->getReturn();
    }

    /**
     * @return array<string, mixed>
     */
    private static function observeVectorRaw(string $name): array
    {
        $vector = Support::vector($name);
        $expect = $vector['expect'];

        try {
            $actual = self::verifyVector($vector);
        } catch (\Throwable $error) {
            $actual = $error;
        }
        $expected = isset($expect['error']) ? ['error' => $expect['error']] : ['value' => $expect['event']];

        return [
            'kind' => 'vector',
            'pass' => 'in-process',
            'outcome' => self::observeOutcome($actual, $expected),
        ];
    }

    /**
     * Run a scenario that applies: build its client through the public constructor, run its steps and record what the
     * SDK and the seams observed.
     *
     * @return array<string, mixed>
     */
    private static function observeScenario(string $id, ?string $case, bool $socket, ?MockServer $server, string $http): array
    {
        $scenario = Support::scenario($id, $case);
        $clockSpec = $scenario['clock'] ?? [];
        $start = Support::parseTime($clockSpec['start'] ?? '2026-12-01T12:00:00Z');
        $clock = new VirtualClock($start, (float) ($clockSpec['serverOffset'] ?? 0), $start, (float) ($clockSpec['sleepOverrun'] ?? 0));
        $pass = $socket ? 'socket' : 'in-process';
        $sessionId = null;
        $proxyEnv = [];

        try {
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
                $proxyEnv = self::setProxyEnv($scenario['client']['env'] ?? []);
            }
            $expected = $scenario['expect'];
            $form = (string) ($scenario['client']['options']['httpClient'] ?? 'sdk');
            $injected = $socket ? HttpClients::injected($http, $form) : null;
            $logger = null;
            $built = self::construct($scenario, $injected, $logger);
            $construct = null;
            if (isset($expected['construct'])) {
                $construct = self::observeConstruct($built, $expected['construct']);
                if (($scenario['steps'] ?? []) === [] || isset($expected['construct']['error']) || $built instanceof \Throwable) {
                    return [
                        'kind' => 'scenario',
                        'pass' => ($scenario['steps'] ?? []) === [] ? 'in-process' : $pass,
                        'construct' => $construct,
                        'requests' => [],
                    ];
                }
            }
            if ($built instanceof \Throwable) {
                throw new \RuntimeException('unexpected construction error '.$built::class.': '.$built->getMessage());
            }

            $keys = new KeySeam($scenario['keys'] ?? null);
            $random = self::sequence($scenario['random'] ?? [0]);
            $limit = (float) ($scenario['client']['seams']['bodyInactivityLimit']['seconds'] ?? Defaults::BODY_INACTIVITY_LIMIT);
            $seams = new Seams($clock, $random, $keys->maker(), $limit);
            $scripted = null;
            if ($socket) {
                \assert($server !== null);
                $server->request('DELETE', '/_mock/connects');
                $transport = HttpClients::transport($http, $form);
            } else {
                $basePath = \rtrim((string) \parse_url(ClientFactory::config($built)->baseUrl, PHP_URL_PATH), '/');
                $scripted = new ScriptedTransport($scenario, $clock, $basePath, $limit);
                $transport = $form === 'marker-header' ? MarkerClients::transport($scripted) : $scripted;
            }
            $client = ClientFactory::withSeams($built, $transport, $seams);

            $cancels = [];
            foreach ($scenario['steps'] as $step) {
                if (isset($step['cancel'])) {
                    $cancels[] = $step;
                }
            }
            $startedAt = $clock->monotonic();
            $realStarted = \microtime(true);
            $steps = [];
            foreach ($scenario['steps'] as $step) {
                if (isset($step['cancel'])) {
                    continue;
                }
                $calls = $step['parallel'] ?? [$step];
                $clock->watchBounds($calls);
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
            $observation = [
                'kind' => 'scenario',
                'pass' => $pass,
                'steps' => self::observeSteps($steps, $expected),
                'startedAt' => $startedAt,
                'elapsed' => $elapsed,
                'realTime' => \microtime(true) - $realStarted,
                'keysAsked' => $keys->asked(),
            ];
            if (\array_key_exists('loggerCalled', $expected)) {
                $observation['loggerCalled'] = $logger !== null && $logger->called;
            }
            if ($construct !== null) {
                $observation['construct'] = $construct;
            }
            if ($scripted !== null) {
                $observation['requests'] = $scripted->requests;
            } else {
                \assert($server !== null);
                $verdict = $server->verdict((string) $sessionId);
                if (\is_file(\dirname(__DIR__, 2).'/build/debug')) {
                    \fwrite(STDERR, \json_encode($verdict, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
                }
                $observation['server'] = [
                    'failures' => $verdict['failures'] ?? [],
                    'unconsumed' => $verdict['unconsumed'] ?? [],
                    'unchecked' => $verdict['unchecked'] ?? [],
                ];
                if (($scenario['expect']['proxySawConnect'] ?? null) === 'record') {
                    $connects = $server->request('GET', '/_mock/connects')['connects'] ?? [];
                    $observation['proxySawConnect'] = $connects !== [];
                }
            }

            return $observation;
        } finally {
            self::restoreEnv($proxyEnv);
        }
    }

    /**
     * @param array<string, mixed> $steps
     * @param array<string, mixed> $expected
     *
     * @return array<string, array<string, mixed>>
     */
    private static function observeSteps(array $steps, array $expected): array
    {
        $out = [];
        foreach ($steps as $stepId => $outcome) {
            $wanted = $expected['steps'][$stepId] ?? null;
            $out[(string) $stepId] = self::observeOutcome($outcome, \is_array($wanted) ? $wanted : null);
        }

        return $out;
    }

    /**
     * Turn one SDK step outcome into the raw outcome the central checker reads.
     *
     * @param null|array<string, mixed> $expected
     *
     * @return array<string, mixed>
     */
    private static function observeOutcome(mixed $outcome, ?array $expected): array
    {
        if ($outcome instanceof BindingFailure) {
            return ['kind' => 'binding-error', 'type' => 'BindingError', 'message' => $outcome->getMessage()];
        }
        if ($outcome instanceof Cancelled) {
            return ['kind' => 'cancelled', 'type' => 'Cancelled'];
        }
        if ($outcome instanceof \Throwable) {
            return self::observeError($outcome, $expected);
        }
        $observation = [
            'kind' => 'value',
            'type' => \get_debug_type($outcome),
            'value' => Normaliser::value($outcome),
        ];
        if (($expected['secretsAbsent'] ?? false) === true) {
            $observation['strings'] = \array_values(Forms::of($outcome));
        }
        if ($expected !== null && \array_key_exists('stringFormsOmit', $expected)) {
            $observation['displayStrings'] = Forms::display($outcome);
        }
        if ($outcome instanceof ResponseMeta) {
            $observation['hasMeta'] = true;
            $observation['meta'] = Normaliser::value($outcome);
        } elseif (\is_object($outcome) && \property_exists($outcome, 'meta')) {
            $observation['hasMeta'] = true;
            $meta = $outcome->meta;
            $observation['meta'] = $meta === null ? null : Normaliser::value($meta);
        } else {
            $observation['hasMeta'] = false;
            $observation['meta'] = null;
        }

        return $observation;
    }

    /**
     * @param null|array<string, mixed> $expected
     *
     * @return array<string, mixed>
     */
    private static function observeError(\Throwable $error, ?array $expected): array
    {
        $wanted = \is_array($expected['error'] ?? null) ? $expected['error'] : [];
        $observation = [
            'kind' => 'error',
            'type' => \get_debug_type($error),
            'error' => Normaliser::error($error),
            'cause' => $error->getPrevious() !== null ? true : null,
        ];
        if (($wanted['secretsAbsent'] ?? false) === true) {
            $observation['strings'] = \array_values(Forms::of($error));
        }
        if (\array_key_exists('serialisedKeeps', $wanted) || \array_key_exists('serialisedDrops', $wanted)) {
            $observation['serialised'] = ErrorForms::serialisedFields($error);
        }

        return $observation;
    }

    /**
     * The construction observation: the error, or the client's environment, base URL and defaults.
     *
     * @param array<string, mixed> $expected the `expect.construct` entry
     *
     * @return array<string, mixed>
     */
    private static function observeConstruct(AlsoAskedClient|\Throwable $built, array $expected): array
    {
        if ($built instanceof \Throwable) {
            return self::observeError($built, $expected);
        }
        if (isset($expected['error'])) {
            return ['kind' => 'value', 'type' => \get_debug_type($built)];
        }
        $config = ClientFactory::config($built);
        $observation = [
            'kind' => 'value',
            'type' => \get_debug_type($built),
            'value' => ['environment' => $built->environment()?->value, 'baseUrl' => $config->baseUrl, 'defaults' => $config->defaults()],
        ];
        if (($expected['secretsAbsent'] ?? false) === true) {
            $observation['strings'] = \array_values(Forms::of($built));
        }
        if (\array_key_exists('stringFormsOmit', $expected)) {
            $observation['displayStrings'] = Forms::display($built);
        }

        return $observation;
    }

    /**
     * The results key of a scenario or case.
     */
    private static function key(string $id, ?string $case): string
    {
        return $id.($case !== null ? '#'.$case : '');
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
            foreach (\array_unique([$name, \strtolower($name)]) as $variant) {
                $current = \getenv($variant);
                $previous[$variant] = $current === false ? null : $current;
                \putenv("{$variant}={$value}");
                $_SERVER[$variant] = $value;
            }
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
     * The first runtime condition, of the scenario's and then the case's (contract/requires.json), that this HTTP stack
     * doesn't meet.
     *
     * @param array<string, mixed> $scenario
     */
    private static function unmetRequirement(array $scenario, ?string $caseRequires, string $http): ?string
    {
        foreach ([$scenario['requires'] ?? null, $caseRequires] as $requires) {
            if (\is_string($requires) && !HttpClients::meets($http, $requires, $scenario)) {
                return $requires;
            }
        }

        return null;
    }

    /**
     * Build the scenario's client as a caller would: through the public constructor or `fromEnv()`, with only the
     * options the scenario states and the HTTP client it injects. The construction error, if any, is returned.
     *
     * @param array<string, mixed> $scenario
     * @param null|ThrowingLogger $logger the logger installed for the throwing-logger scenario, if any
     */
    private static function construct(
        #[\SensitiveParameter]
        array $scenario,
        ?object $httpClient,
        ?ThrowingLogger &$logger = null,
    ): AlsoAskedClient|\Throwable {
        $client = $scenario['client'] ?? [];
        $arguments = self::constructorOptions($client['options'] ?? []);
        if (($client['seams']['logger'] ?? null) === 'throwing') {
            $logger = new ThrowingLogger();
            $arguments['logger'] = $logger;
        }
        if ($httpClient !== null) {
            $arguments['httpClient'] = $httpClient;
        }

        try {
            if (($client['construct'] ?? null) !== 'fromEnv') {
                return new AlsoAskedClient(Support::apiKey($scenario), ...$arguments);
            }
            $previous = [\getenv('ALSOASKED_API_KEY'), \getenv('ALSOASKED_BASE_URL')];
            \putenv('ALSOASKED_API_KEY='.Support::apiKey($scenario));
            $envBase = $client['env']['ALSOASKED_BASE_URL'] ?? null;
            \putenv($envBase !== null ? 'ALSOASKED_BASE_URL='.self::replaceMock((string) $envBase) : 'ALSOASKED_BASE_URL');

            try {
                return AlsoAskedClient::fromEnv(...$arguments);
            } finally {
                \putenv($previous[0] === false ? 'ALSOASKED_API_KEY' : 'ALSOASKED_API_KEY='.$previous[0]);
                \putenv($previous[1] === false ? 'ALSOASKED_BASE_URL' : 'ALSOASKED_BASE_URL='.$previous[1]);
            }
        } catch (\Throwable $error) {
            return $error;
        }
    }

    /**
     * The constructor's named arguments for the options a scenario states, and no others: a duration as its seconds
     * (a `$number` tag resolved), anything else as given.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function constructorOptions(array $options): array
    {
        $arguments = [];
        foreach ($options as $name => $value) {
            $arguments[$name] = match ($name) {
                'environment' => Environment::tryFrom((string) $value),
                'baseUrl' => \is_string($value) ? self::replaceMock($value) : $value,
                'requestTimeout', 'maxRetryWait' => self::resolveOne($value, []),
                default => $value,
            };
        }
        unset($arguments['httpClient']);

        return $arguments;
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
            $args = self::resolve($call['args'] ?? [], $steps);
        } catch (BindingFailure $failure) {
            return $failure;
        }

        try {
            // iterateSearches' deadline bounds each page, so it stays a number of seconds (CONTRACT.md, section 2.8).
            return self::dispatch($client, $call['call'], $call['call'] === 'helper.iterateSearches' ? $args : self::pointInTime($args, $clock));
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
        $unknown = \array_diff(\array_keys($args), self::STEP_ARGUMENTS[$call] ?? []);
        if ($unknown !== []) {
            throw new \LogicException("unknown argument(s) for {$call}: ".\implode(', ', $unknown));
        }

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

        $requestTimeout = $args['requestTimeout'] ?? null;
        $maxRetries = $args['maxRetries'] ?? null;
        $maxRetryWait = $args['maxRetryWait'] ?? null;

        return match ($call) {
            'op.getAccount' => $client->getAccount(deadline: $args['deadline'] ?? null, requestTimeout: $requestTimeout, maxRetries: $maxRetries, maxRetryWait: $maxRetryWait),
            'op.getSearch' => $client->getSearch($args['searchId'], deadline: $args['deadline'] ?? null, requestTimeout: $requestTimeout, maxRetries: $maxRetries, maxRetryWait: $maxRetryWait),
            'op.deleteSearch' => $client->deleteSearch($args['searchId'], deadline: $args['deadline'] ?? null, requestTimeout: $requestTimeout, maxRetries: $maxRetries, maxRetryWait: $maxRetryWait),
            'op.listSearches' => $client->listSearches($args['page'] ?? null, $args['count'] ?? null, $args['deadline'] ?? null, requestTimeout: $requestTimeout, maxRetries: $maxRetries, maxRetryWait: $maxRetryWait),
            'op.performSearch' => $client->performSearch($args['terms'], $options, $args['waitTimeout'] ?? null, $args['deadline'] ?? null, requestTimeout: $requestTimeout, maxRetries: $maxRetries, maxRetryWait: $maxRetryWait),
            'op.startSearch' => $client->startSearch($args['terms'], $options, $args['deadline'] ?? null, requestTimeout: $requestTimeout, maxRetries: $maxRetries, maxRetryWait: $maxRetryWait),
            'helper.waitForSearch' => $client->waitForSearch($args['searchId'], $args['waitTimeout'] ?? null, $args['deadline'] ?? null, requestTimeout: $requestTimeout, maxRetries: $maxRetries, maxRetryWait: $maxRetryWait),
            'helper.iterateSearches' => \iterator_to_array($client->iterateSearches($args['page'] ?? null, $args['count'] ?? null, $args['deadline'] ?? null, requestTimeout: $requestTimeout, maxRetries: $maxRetries, maxRetryWait: $maxRetryWait), false),
            'helper.newIdempotencyKey' => $client->newIdempotencyKey(),
            'helper.verifyWebhook' => self::verifyVector(Support::vector($args['vector'])),
            'helper.signWebhookForTesting' => self::signVector(Support::vector($args['vector'])),
            'helper.sampleWebhookBody' => ['sha256' => \hash('sha256', WebhookSigner::sampleBody())],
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
        $timestamp = $vector['signedWith']['signedTimestamp'] ?? $vector['now'];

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
            $ref = (string) $item['$ref'];
            $resolved = Bindings::resolve($ref, $steps);
            if (!$resolved['found']) {
                throw new BindingFailure($ref);
            }

            return $resolved['value'];
        }
        if (isset($item['$number'])) {
            return ['NaN' => NAN, 'Infinity' => INF, '-Infinity' => -INF][$item['$number']];
        }
        if (\array_key_exists('seconds', $item) && \count($item) === 1) {
            return self::resolveOne($item['seconds'], $steps);
        }

        return self::resolve($item, $steps);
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
