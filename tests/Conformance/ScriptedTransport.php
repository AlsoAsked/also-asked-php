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
     */
    public function __construct(
        private readonly array $scenario,
        private readonly VirtualClock $clock,
        private readonly string $basePath,
        private readonly float $inactivityLimit = Defaults::BODY_INACTIVITY_LIMIT,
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
            if (!Normaliser::sameJson($actual, $expectedBody['json'] ?? null)) {
                $problems[] = 'body '.\json_encode($actual).' != '.\json_encode($expectedBody['json'] ?? null);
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
            if ($name === 'X-Api-Key') {
                $value = Support::apiKey($this->scenario);
            }
            $problems = [...$problems, ...self::headerProblems($name, $actual, $value)];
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

        return $this->reply($exchange, $expected);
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
     * @param array<string, mixed> $exchange
     * @param array<string, mixed> $expected
     */
    private function reply(array $exchange, array $expected): Reply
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
            $at = $this->clock->now() + $this->clock->serverOffset;
            if (($expected['window'] ?? null) !== null) {
                $at = $this->clock->start + $this->clock->serverOffset + (float) $expected['window'][0];
            }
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

            return new Reply($status, $headers, new ScriptedBody([\substr($body, 0, $half), \substr($body, $half)], null, $this->pause($gap)));
        }

        return new Reply($status, $headers, new ScriptedBody([$body]));
    }

    /**
     * The mid-body pause of `bodyGap` on the virtual clock, where a cancellation can fall: a pause past the body
     * inactivity limit ends at the limit, and the read fails as timed out.
     *
     * @return \Closure(): void
     */
    private function pause(float $gap): \Closure
    {
        return function () use ($gap): void {
            $this->clock->sleep(\min($gap, $this->inactivityLimit));
            if ($gap > $this->inactivityLimit) {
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
     * @return list<string>
     */
    private static function headerProblems(string $name, ?string $actual, mixed $value): array
    {
        if ($name === 'Idempotency-Key' && \is_string($value) && \str_starts_with($value, '$')) {
            return $actual === null || \preg_match('/^[0-9a-f-]{36}$/', $actual) !== 1 ? ["header {$name} {$actual} is no UUID"] : [];
        }
        if (\is_array($value) && isset($value['$ref'])) {
            return [];
        }
        if (\is_array($value) && isset($value['mediaType'])) {
            return $actual === null || \trim(\explode(';', $actual)[0]) !== $value['mediaType'] ? ["header {$name} {$actual} mediaType {$value['mediaType']}"] : [];
        }
        if (\is_array($value) && isset($value['pattern'])) {
            return $actual === null || \preg_match('~'.\str_replace('~', '\~', $value['pattern']).'~', $actual) !== 1
                ? ["header {$name} {$actual} !~ {$value['pattern']}"]
                : [];
        }
        if (\is_array($value) && \array_key_exists('$uuid4', $value)) {
            return $actual === null || \preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $actual) !== 1
                ? ["header {$name} {$actual} !~ uuid4"]
                : [];
        }

        return $actual !== $value ? ["header {$name} {$actual} != ".\json_encode($value)] : [];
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
