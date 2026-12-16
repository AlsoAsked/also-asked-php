<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Http\Transport\Transport;
use AlsoAsked\Api\Internal\Http\Transport\TransportFailure;

/**
 * Answers the SDK's requests from a scenario's script on virtual time, and records what each request got wrong.
 */
final class ScriptedTransport implements Transport
{
    /** @var list<array<string, mixed>> */
    public array $exchanges;

    /** @var list<string> */
    public array $unexpected = [];

    /** @var list<array{request: string, at: float, origin: null|float}> */
    public array $log = [];

    private int $index = 0;

    /** @var array<int, list<array<string, mixed>>> */
    private array $laneExchanges = [];

    /** @var array<int, int> */
    private array $lanePositions = [];

    /** @var array<string, int> */
    private array $laneByKey = [];

    /** @var array<int, float> */
    private array $laneStarted = [];

    /**
     * @param array<string, mixed> $scenario
     * @param null|\Closure(string): array{found: bool, value: mixed} $resolve resolves a header's `$ref` binding
     */
    public function __construct(
        private readonly array $scenario,
        private readonly VirtualClock $clock,
        private readonly string $basePath,
        private readonly float $inactivityLimit = Defaults::BODY_INACTIVITY_LIMIT,
        private readonly ?\Closure $resolve = null,
    ) {
        $this->exchanges = $scenario['exchanges'] ?? [];
        foreach ($this->exchanges as $position => $exchange) {
            if (isset($exchange['lane'])) {
                $lane = (int) $exchange['lane'];
                $this->laneExchanges[$lane][] = &$this->exchanges[$position];
                $this->lanePositions[$lane] = 0;
            }
        }
        \ksort($this->laneExchanges);
    }

    public function remaining(): int
    {
        return \count($this->exchanges) - $this->consumed();
    }

    #[\Override]
    public function send(Request $request): Reply
    {
        $started = $this->clock->monotonic();
        $path = (string) \parse_url($request->url, PHP_URL_PATH);
        $path = \str_starts_with($path, $this->basePath) ? \substr($path, \strlen($this->basePath)) : $path;
        $path = $path === '' ? '/' : $path;
        $query = [];
        \parse_str((string) \parse_url($request->url, PHP_URL_QUERY), $query);
        \ksort($query);
        $position = $this->nextExchange($request, $path);
        if ($position === null) {
            $this->unexpected[] = $request->method.' '.$path;

            return new Reply(418, [['Content-Type', 'application/json']], new ScriptedBody(['{"message":"unexpected"}']));
        }
        $exchange = &$this->exchanges[$position];
        $this->log[] = [
            'request' => $request->method.' '.$path.($query === [] ? '' : '?'.\http_build_query($query)),
            'at' => $this->clock->monotonic(),
            'origin' => isset($exchange['lane']) ? ($this->laneStarted[(int) $exchange['lane']] ?? 0.0) : null,
        ];
        $expected = $exchange['request'];
        $problems = [];
        $window = $expected['window'] ?? null;
        $lane = $exchange['lane'] ?? null;
        if ($window !== null) {
            $elapsed = $lane !== null ? $this->clock->monotonic() - ($this->laneStarted[(int) $lane] ?? 0.0) : $this->clock->monotonic();
            if (!($window[0] <= $elapsed && $elapsed <= $window[1])) {
                $problems[] = "request at {$elapsed} outside window {$window[0]}..{$window[1]}";
            }
        }
        $expectedLimit = $expected['timeToHeaders'] ?? null;
        if ($expectedLimit !== null && \abs($request->timeToHeaders - (float) $expectedLimit) > 0.05) {
            $problems[] = "timeToHeaders {$request->timeToHeaders} != {$expectedLimit}";
        }
        if ($request->method !== $expected['method']) {
            $problems[] = "method {$request->method} != {$expected['method']}";
        }
        if ($path !== $expected['path']) {
            $problems[] = "path {$path} != {$expected['path']}";
        }
        $expectedQuery = $expected['query'] ?? [];
        if (self::stringify($query) !== self::stringify($expectedQuery)) {
            $problems[] = 'query '.\json_encode($query).' != '.\json_encode($expectedQuery);
        }
        $expectedBody = $expected['body'] ?? null;
        if ($expectedBody !== null) {
            $actual = $request->body === null ? null : \json_decode($request->body, true);
            $expectedJson = $expectedBody['json'] ?? null;
            $types = self::requestBodyTypes((string) $expected['method'], (string) $expected['path']);
            $matches = $types === null
                ? Normaliser::sameJson($actual, $expectedJson)
                : self::schemaJsonEqual($actual, $expectedJson, '', $types);
            if (!$matches) {
                $problems[] = 'body '.\json_encode($actual).' != '.\json_encode($expectedJson);
            }
        } elseif ($request->body !== null && $request->body !== '') {
            $problems[] = 'unexpected body';
        }
        $headers = [];
        foreach ($request->headers as $name => $value) {
            $headers[\strtolower($name)] = $value;
        }
        foreach ($expected['headers']['required'] ?? [] as $name => $value) {
            $actual = $headers[\strtolower($name)] ?? null;
            $count = \count(\array_filter(\array_keys($request->headers), static fn (string $header): bool => \strcasecmp($header, $name) === 0));
            if ($count > 1) {
                $problems[] = "required header {$name} is sent {$count} times";
            }
            $problems = [...$problems, ...self::headerProblems($name, $actual, $value, $this->resolve, $this->scenario)];
        }
        foreach ($expected['headers']['forbidden'] ?? [] as $name) {
            if (isset($headers[\strtolower($name)])) {
                $problems[] = "forbidden header {$name}";
            }
        }
        $problems = [...$problems, ...self::exactlyOnceProblems($expected['headers']['exactlyOnce'] ?? [], $request->headers)];
        $key = $headers['idempotency-key'] ?? null;
        $exchange['key'] = $key;
        $same = $expected['sameIdempotencyKeyAs'] ?? null;
        if ($same !== null) {
            $earlier = null;
            foreach ($this->exchanges as $item) {
                if ($item['id'] === $same) {
                    $earlier = $item;
                }
            }
            if ($earlier === null || ($earlier['key'] ?? null) !== $key) {
                $problems[] = "Idempotency-Key differs from exchange {$same}'s";
            }
        }
        $exchange['failures'] = [...($exchange['failures'] ?? []), ...$problems];

        return $this->reply($exchange, $expected, $position, $request, $started);
    }

    /**
     * The headers of `exactlyOnce` that the request sends other than once, names matched without regard to case.
     *
     * @param list<string> $names
     * @param array<string, string> $sent
     *
     * @return list<string>
     */
    public static function exactlyOnceProblems(array $names, array $sent): array
    {
        $problems = [];
        foreach ($names as $name) {
            $count = \count(\array_filter(\array_keys($sent), static fn (string $header): bool => \strcasecmp($header, $name) === 0));
            if ($count !== 1) {
                $problems[] = "exactlyOnce: header {$name} is sent {$count} times";
            }
        }

        return $problems;
    }

    /**
     * The exchange's window start, or the last earlier window's in script order, else the scenario start: the time Date
     * reports (CONTRACT.md, "Runners").
     */
    private function virtualTime(int $position): float
    {
        for ($index = $position; $index >= 0; --$index) {
            $window = $this->exchanges[$index]['request']['window'] ?? null;
            if (\is_array($window) && \array_key_exists(0, $window)) {
                return (float) $window[0];
            }
        }

        return 0.0;
    }

    /**
     * @param array<string, mixed> $exchange
     * @param array<string, mixed> $expected
     */
    private function reply(array $exchange, array $expected, int $position, Request $request, float $started): Reply
    {
        $reply = $exchange['reply'];
        $fault = $reply['fault'] ?? null;
        if ($fault === 'timeout') {
            $limit = $expected['timeToHeaders'] ?? 60.0;
            $this->clock->sleep((float) $limit);

            throw new TransportFailure('scripted timeout', true);
        }
        if ($fault === 'reset-before-write' || $fault === 'reset-after-write') {
            throw new TransportFailure('scripted reset');
        }
        $delay = (float) ($reply['delayHeaders'] ?? 0);
        if ($delay > 0) {
            $this->clock->sleep($delay);
        }
        $body = Support::replyBody($reply);
        $headers = [];
        foreach ($reply['headers'] ?? [] as [$name, $value]) {
            $headers[] = [$name, $value];
        }
        $omitted = \array_map('strtolower', $reply['omitHeaders'] ?? []);
        $hasDate = false;
        foreach ($headers as [$name]) {
            $hasDate = $hasDate || \strtolower($name) === 'date';
        }
        if (!\in_array('date', $omitted, true) && !$hasDate) {
            $at = $this->clock->start + $this->clock->serverOffset + $this->virtualTime($position);
            $headers[] = ['Date', \gmdate('D, d M Y H:i:s \G\M\T', (int) $at)];
        }
        $status = (int) ($reply['status'] ?? 200);
        if ($fault === 'truncated-body') {
            $full = \strlen($body);
            $headers[] = ['Content-Length', (string) $full];

            return new Reply($status, $headers, new ScriptedBody([\substr($body, 0, \intdiv($full, 2))], 'scripted truncated body'));
        }
        if ($fault === 'bad-encoding') {
            $headers[] = ['Content-Encoding', 'gzip'];
            $body = \substr($body, 0, \intdiv(\strlen($body), 2)).\str_repeat("\x00not-gzip-data", 8);
        } elseif (isset($reply['encoding'])) {
            $encoding = $reply['encoding'];
            $body = (string) \file_get_contents(Support::root().'/scenarios/'.$encoding['file']);
            $headers[] = ['Content-Encoding', $encoding['contentEncoding']];
        }

        $gap = (float) ($reply['bodyGap'] ?? 0);
        if ($gap > 0 && \strlen($body) > 1) {
            $half = \intdiv(\strlen($body), 2);
            $remaining = $request->totalLimit === null
                ? null
                : \max(0.0, $request->totalLimit - ($this->clock->monotonic() - $started));

            return new Reply($status, $headers, new ScriptedBody([\substr($body, 0, $half), \substr($body, $half)], null, $this->pause($gap, $remaining)));
        }

        return new Reply($status, $headers, new ScriptedBody([$body]));
    }

    /**
     * The mid-body pause of `bodyGap` on the virtual clock, where a cancellation can fall: a pause past the body
     * inactivity limit ends at the limit, and the read fails as timed out; a call bound cuts the pause first.
     *
     * @return \Closure(): void
     */
    private function pause(float $gap, ?float $remaining): \Closure
    {
        return function () use ($gap, $remaining): void {
            $wait = \min($gap, $this->inactivityLimit);
            $cutByBound = $remaining !== null && $remaining < $wait;
            $this->clock->sleep($cutByBound ? \max(0.0, $remaining) : $wait);
            if ($gap > $this->inactivityLimit && !$cutByBound) {
                throw new BodyFailure("No body bytes arrived for {$this->inactivityLimit} seconds", true);
            }
        };
    }

    private function consumed(): int
    {
        return $this->index + \array_sum($this->lanePositions);
    }

    private function nextExchange(Request $request, string $path): ?int
    {
        if ($this->laneExchanges === []) {
            if ($this->index >= \count($this->exchanges)) {
                return null;
            }

            return $this->index++;
        }
        $key = $request->headers['Idempotency-Key'] ?? null;
        $lane = null;
        if ($key !== null) {
            $lane = $this->laneByKey[$key] ?? null;
            if ($lane === null) {
                foreach (\array_keys($this->laneExchanges) as $candidate) {
                    if ($this->lanePositions[$candidate] < \count($this->laneExchanges[$candidate]) && !\in_array($candidate, $this->laneByKey, true)) {
                        $lane = $candidate;
                        $this->laneByKey[$key] = $candidate;

                        break;
                    }
                }
            }
        } else {
            foreach (\array_keys($this->laneExchanges) as $candidate) {
                $items = $this->laneExchanges[$candidate];
                $next = $this->lanePositions[$candidate];
                if ($next >= \count($items)) {
                    continue;
                }
                $want = $items[$next]['request'];
                if ($want['method'] === $request->method && $want['path'] === $path) {
                    $lane = $candidate;

                    break;
                }
            }
        }
        if ($lane === null || $this->lanePositions[$lane] >= \count($this->laneExchanges[$lane])) {
            return null;
        }
        $slot = $this->lanePositions[$lane]++;
        $this->laneStarted[$lane] ??= $this->clock->monotonic();
        $target = $this->laneExchanges[$lane][$slot]['id'];
        foreach ($this->exchanges as $position => $exchange) {
            if ($exchange['id'] === $target) {
                return $position;
            }
        }

        return null;
    }

    /**
     * @param null|\Closure(string): array{found: bool, value: mixed} $resolve
     * @param null|array<string, mixed> $scenario
     *
     * @return list<string>
     */
    private static function headerProblems(string $name, ?string $actual, mixed $value, ?\Closure $resolve = null, ?array $scenario = null): array
    {
        if ($actual === null) {
            return ["missing header {$name}"];
        }
        if (\is_array($value) && isset($value['$ref'])) {
            $ref = (string) $value['$ref'];
            if ($resolve === null) {
                return ["header {$name} binding {$ref} has no step resolver"];
            }
            $resolved = $resolve($ref);
            if (!\is_array($resolved) || ($resolved['found'] ?? false) !== true) {
                return ["header {$name} binding {$ref} names a value no step produced"];
            }
            $wanted = $resolved['value'];
            if (!\is_string($wanted)) {
                return ["header {$name} binding {$ref} isn't a string"];
            }

            return $actual === $wanted ? [] : ["header {$name} {$actual} != the value of {$ref}"];
        }
        if (\is_array($value) && isset($value['mediaType'])) {
            return \trim(\explode(';', $actual)[0]) !== $value['mediaType'] ? ["header {$name} {$actual} mediaType {$value['mediaType']}"] : [];
        }
        if (\is_array($value) && isset($value['pattern'])) {
            return \preg_match('~'.\str_replace('~', '\~', $value['pattern']).'~', $actual) !== 1
                ? ["header {$name} {$actual} !~ {$value['pattern']}"]
                : [];
        }
        if (\is_array($value) && \array_key_exists('$uuid4', $value)) {
            return \preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $actual) !== 1
                ? ["header {$name} {$actual} !~ uuid4"]
                : [];
        }
        if (\is_string($value) && \str_starts_with($value, '$')) {
            return self::placeholderProblems($name, $actual, $value, $scenario);
        }

        return $actual !== $value ? ["header {$name} {$actual} != ".\json_encode($value)] : [];
    }

    /**
     * @param null|array<string, mixed> $scenario
     *
     * @return list<string>
     */
    private static function placeholderProblems(string $name, string $actual, string $value, ?array $scenario): array
    {
        return match ($value) {
            '$any' => [],
            '$uuid4' => \preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $actual) === 1
                ? []
                : ["header {$name} {$actual} !~ uuid4"],
            '$apiKey' => $actual === Support::apiKey($scenario ?? []) && $actual !== ''
                ? []
                : ["header {$name} isn't the scenario's API key (".\strlen($actual).' characters sent)'],
            '$sandboxKey', '$liveKey' => $actual === Support::apiKey(['client' => ['apiKey' => $value]])
                ? []
                : ["header {$name} isn't the {$value} key"],
            default => ["header {$name} has unsupported placeholder {$value}"],
        };
    }

    /**
     * The request body's JSON types by JSON pointer for an operation, from spec/requests.json, or null when the
     * operation has no body schema.
     *
     * @return null|array<string, string>
     */
    private static function requestBodyTypes(string $method, string $path): ?array
    {
        static $operations = null;
        if ($operations === null) {
            $document = Support::json(Support::root().'/spec/requests.json');
            $operations = \is_array($document['operations'] ?? null) ? $document['operations'] : [];
        }
        $prefix = \strtoupper($method).' ';
        foreach ($operations as $key => $operation) {
            if (!\is_string($key) || !\str_starts_with($key, $prefix) || !\is_array($operation)) {
                continue;
            }
            if (!self::pathMatches(\substr($key, \strlen($prefix)), $path)) {
                continue;
            }
            $body = $operation['body'] ?? null;

            return \is_array($body) ? $body : null;
        }

        return null;
    }

    private static function pathMatches(string $template, string $path): bool
    {
        $wanted = \explode('/', $template);
        $given = \explode('/', $path);
        if (\count($wanted) !== \count($given)) {
            return false;
        }
        foreach ($wanted as $index => $segment) {
            if (\preg_match('/^\{[^}]+\}$/', $segment) === 1) {
                continue;
            }
            if ($segment !== ($given[$index] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Compare parsed JSON with the request manifest's field types: `number` fields by value, `integer` fields only as
     * integers, and every other field with the JSON type it must have (mock/server.py json_equal).
     *
     * @param array<string, string> $types JSON pointer to JSON type
     */
    private static function schemaJsonEqual(mixed $actual, mixed $expected, string $pointer, array $types): bool
    {
        if (\is_bool($expected) || \is_bool($actual)) {
            return $actual === $expected;
        }
        if (\is_int($expected) || \is_float($expected) || \is_int($actual) || \is_float($actual)) {
            if (!(\is_int($actual) || \is_float($actual)) || !(\is_int($expected) || \is_float($expected))) {
                return false;
            }
            $kind = $types[$pointer] ?? null;
            if ($kind === 'number') {
                return (float) $actual === (float) $expected;
            }
            if ($kind === 'integer') {
                return \is_int($actual) && \is_int($expected) && $actual === $expected;
            }

            return \gettype($actual) === \gettype($expected) && $actual === $expected;
        }
        if (\is_array($expected) && \is_array($actual)) {
            if (\count($actual) !== \count($expected)) {
                return false;
            }
            foreach ($expected as $key => $item) {
                if (!\array_key_exists($key, $actual)) {
                    return false;
                }
                $child = \is_int($key) ? $pointer.'/*' : $pointer.'/'.$key;
                if (!self::schemaJsonEqual($actual[$key], $item, $child, $types)) {
                    return false;
                }
            }

            return true;
        }

        return $actual === $expected;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, string>
     */
    private static function stringify(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $out[$key] = \is_scalar($value) ? (string) $value : \json_encode($value);
        }
        \ksort($out);

        return $out;
    }
}
