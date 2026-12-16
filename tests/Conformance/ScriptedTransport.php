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
 * Answers the SDK's requests from a scenario's script on virtual time and records the raw request trace.
 */
final class ScriptedTransport implements Transport
{
    /** @var list<array<string, mixed>> the requests received, with the exchange each consumed */
    public array $requests = [];

    private int $index = 0;

    /** @var list<array<string, mixed>> */
    private array $exchanges;

    /** @var array<int, list<int>> the positions of each lane's exchanges */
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
        array $scenario,
        private readonly VirtualClock $clock,
        private readonly string $basePath,
        private readonly float $inactivityLimit = Defaults::BODY_INACTIVITY_LIMIT,
    ) {
        $this->exchanges = $scenario['exchanges'] ?? [];
        foreach ($this->exchanges as $position => $exchange) {
            if (isset($exchange['lane'])) {
                $lane = (int) $exchange['lane'];
                $this->laneExchanges[$lane][] = $position;
                $this->lanePositions[$lane] = 0;
            }
        }
        \ksort($this->laneExchanges);
    }

    #[\Override]
    public function send(Request $request): Reply
    {
        $started = $this->clock->monotonic();
        $urlPath = (string) \parse_url($request->url, PHP_URL_PATH);
        $path = \str_starts_with($urlPath, $this->basePath) ? \substr($urlPath, \strlen($this->basePath)) : $urlPath;
        $path = $path === '' ? '/' : $path;
        $record = [
            'exchange' => null,
            'method' => $request->method,
            'path' => $path,
            'urlPath' => $urlPath,
            'query' => self::queryPairs((string) \parse_url($request->url, PHP_URL_QUERY)),
            'headers' => self::headerPairs($request->headers),
            'body' => self::body($request->body),
            'bodyPresent' => $request->body !== null && $request->body !== '',
            'timeToHeaders' => $request->timeToHeaders,
            'at' => $started,
            'laneStartedAt' => null,
        ];
        $position = $this->nextExchange($request, $path);
        if ($position === null) {
            $this->requests[] = $record;

            return new Reply(418, [['Content-Type', 'application/json']], new ScriptedBody(['{"message":"unexpected"}']));
        }
        $exchange = $this->exchanges[$position];
        $record['exchange'] = $exchange['id'];
        if (isset($exchange['lane'])) {
            $record['laneStartedAt'] = $this->laneStarted[(int) $exchange['lane']] ?? null;
        }
        $this->requests[] = $record;

        return $this->reply($exchange, $exchange['request'], $position, $request, $started);
    }

    /**
     * @return list<array{string, string}>
     */
    private static function queryPairs(string $query): array
    {
        if ($query === '') {
            return [];
        }
        $pairs = [];
        foreach (\explode('&', $query) as $part) {
            if ($part === '') {
                continue;
            }
            [$name, $value] = \array_pad(\explode('=', $part, 2), 2, '');
            $pairs[] = [\urldecode($name), \urldecode($value)];
        }

        return $pairs;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<array{string, string}>
     */
    private static function headerPairs(array $headers): array
    {
        $pairs = [];
        foreach ($headers as $name => $value) {
            $pairs[] = [(string) $name, (string) $value];
        }

        return $pairs;
    }

    private static function body(?string $body): mixed
    {
        if ($body === null || $body === '') {
            return null;
        }

        try {
            return \json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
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
                $want = $this->exchanges[$items[$next]]['request'];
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

        return $this->laneExchanges[$lane][$slot];
    }
}
