<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Transport;
use AlsoAsked\Api\Internal\WebhookVerifier;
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

    private function __construct() {}

    /**
     * @return array{status: string, pass: list<string>, reason?: string, note?: string}
     */
    public static function run(string $id, ?string $case, bool $socket = false, ?MockServer $server = null, string $http = 'guzzle-curl'): array
    {
        $scenario = Support::scenario($id, $case);
        $clockSpec = $scenario['clock'] ?? [];
        $start = Support::parseTime($clockSpec['start'] ?? '2026-12-01T12:00:00Z');
        $clock = new VirtualClock($start, (float) ($clockSpec['serverOffset'] ?? 0), $start);
        $pass = $socket ? 'socket' : 'in-process';
        $sessionId = null;
        $inapplicable = $socket ? HttpClients::inapplicable($http, $scenario) : null;
        if ($inapplicable !== null) {
            return ['status' => 'not-applicable', 'reason' => "{$http}: {$inapplicable}", 'pass' => []];
        }
        if ($socket && !self::requirementHolds($scenario['requires'] ?? null, $http)) {
            return ['status' => 'not-applicable', 'reason' => "{$http}: {$scenario['requires']}", 'pass' => []];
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
        $constructFailures = [];
        if (isset($expected['construct'])) {
            $constructFailures = self::construct($scenario, $expected['construct']);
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
            $transport = $scripted;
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
                $steps[$call['id']] = self::invoke($call, $client, $steps);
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

        return $note === null ? Support::result($failures, $pass) : [...Support::result($failures, $pass), 'note' => $note];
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
     * Whether the HTTP stack meets the runtime condition a scenario requires. Symfony's curl client resends a GET
     * itself, up to twice, when the connection resets before any response bytes (CurlResponse::perform), so the server
     * sees more requests than the SDK made attempts; every other stack, and every in-process run, meets it.
     */
    private static function requirementHolds(mixed $requires, string $http): bool
    {
        return !\is_string($requires) || !\in_array($http, ['symfony-curl', 'symfony-psr18'], true) || !\str_contains($requires, 'resend a GET');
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
            isset($options['requestTimeout']) ? (float) $options['requestTimeout']['seconds'] : null,
            (int) ($options['maxRetries'] ?? 2),
            (float) ($options['maxRetryWait']['seconds'] ?? 60.0),
            $options['userAgentSuffix'] ?? null,
        );

        return ClientFactory::create($config, $transport, $seams);
    }

    /**
     * @param array<string, mixed> $scenario
     * @param array<string, mixed> $expected
     *
     * @return list<string>
     */
    private static function construct(array $scenario, array $expected): array
    {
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
        $failures = [];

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
                return ["unexpected construction error {$error->getMessage()}"];
            }
            $actual = Normaliser::error($error);
            $want = $expected['error'];
            if (($actual['class'] ?? null) !== $want['class']) {
                $failures[] = "construct class {$actual['class']} != {$want['class']}";
            }
            foreach ($want['messageContains'] ?? [] as $text) {
                if (!\str_contains((string) $actual['message'], Support::fill($text, $scenario))) {
                    $failures[] = "construct message lacks {$text}";
                }
            }
            if (($want['secretsAbsent'] ?? false) && $key !== '' && self::leaks($error, $key)) {
                $failures[] = 'API key appears in construction error';
            }

            return $failures;
        }
        if (isset($expected['error'])) {
            return ['construction succeeded'];
        }
        $value = ['environment' => $built->environment()?->value, 'baseUrl' => $built->__debugInfo()['baseUrl'], 'defaults' => Defaults::dump()];
        $failures = Normaliser::missing($value, $expected['value'], 'construct');
        if (($expected['secretsAbsent'] ?? false) && $key !== '') {
            foreach ([\print_r($built, true), \serialize($built)] as $form) {
                if (\str_contains($form, $key)) {
                    $failures[] = 'API key appears in the client';
                }
            }
        }

        return $failures;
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
    private static function invoke(array $call, AlsoAskedClient $client, array $steps): mixed
    {
        if (!isset($call['call'])) {
            return null;
        }

        try {
            return self::dispatch($client, $call['call'], self::resolve($call['args'] ?? [], $steps));
        } catch (Cancelled $cancelled) {
            return $cancelled;
        } catch (\Throwable $error) {
            return $error;
        }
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
    private static function verifyVector(array $vector): mixed
    {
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
    private static function signVector(array $vector): array
    {
        $timestamp = $vector['signedWith']['timestamp'] ?? $vector['now'];

        return WebhookSigner::sign((string) \base64_decode($vector['body']['base64'], true), self::vectorKey($vector), (int) $timestamp);
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<string, mixed>    $steps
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
                    if (\preg_match_all('/./su', (string) ($error['bodyExcerpt'] ?? '')) !== $value) {
                        $failures[] = "{$stepId}: bodyExcerpt length != {$value}";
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
                    $failures[] = "{$stepId}: {$name} missing";
                }
            }
            foreach ($want['absent'] ?? [] as $name) {
                if (($error[$name] ?? null) !== null) {
                    $failures[] = "{$stepId}: {$name} present";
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
            if (($want['secretsAbsent'] ?? false) && Support::apiKey($scenario) !== '' && self::leaks($actual, Support::apiKey($scenario))) {
                $failures[] = "{$stepId}: API key appears in error forms";
            }
            foreach ($want['fields'] ?? [] as $name => $value) {
                if (!Normaliser::match($error[$name] ?? null, $value)) {
                    $failures[] = "{$stepId}: field {$name} mismatch";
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

        return $failures;
    }

    private static function leaks(\Throwable $error, string $secret): bool
    {
        $forms = [(string) $error, \serialize($error)];
        for ($previous = $error->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            $forms[] = (string) $previous;
        }
        foreach ($forms as $form) {
            if (\str_contains($form, $secret)) {
                return true;
            }
        }

        return false;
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
