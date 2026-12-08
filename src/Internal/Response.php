<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Model\RateLimit;
use AlsoAsked\Api\Model\ResponseMeta;

/**
 * A complete response: status, headers and the decoded body, with the IDs of the attempts of its call.
 *
 * @internal
 */
final class Response
{
    /** @var list<string> */
    public array $requestIds = [];

    /** @var list<string> */
    public array $rayIds = [];

    public int $attempts = 0;

    /**
     * @param list<array{string, string}> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        public float $arrivedAt = 0.0,
        public readonly ?string $unsupportedEncoding = null,
    ) {}

    public function header(string $name): ?string
    {
        return Headers::first($this->headers, $name);
    }

    /**
     * Seconds to wait from a `Retry-After`: delta seconds, or an HTTP date minus the response's `Date`.
     *
     * @param float $now the local clock, used only when the response has no `Date`
     */
    public function retryAfter(float $now): ?float
    {
        $value = $this->header('Retry-After');
        if ($value === null) {
            return null;
        }
        if (\preg_match('/^[0-9]+$/D', $value) === 1) {
            return (float) $value;
        }
        $dateHeader = $this->header('Date');
        $base = $now;
        if ($dateHeader !== null) {
            $parsedDate = self::httpDate($dateHeader);
            if ($parsedDate === null) {
                return null;
            }
            $base = (float) $parsedDate;
        }
        $at = self::httpDate($value);
        if ($at === null) {
            return null;
        }

        return \max(0.0, $at - $base);
    }

    /**
     * The metadata the headers carry.
     */
    public function meta(?string $idempotencyKey = null, bool $replayed = false): ResponseMeta
    {
        $credits = $this->header('X-AlsoAsked-Credits');
        $limit = $this->header('X-RateLimit-Limit');
        $remaining = $this->header('X-RateLimit-Remaining');
        $reset = $this->header('X-RateLimit-Reset');
        $rateLimit = null;
        if (
            $limit !== null && $remaining !== null && $reset !== null
            && \preg_match('/^[0-9]+$/D', $limit) === 1
            && \preg_match('/^[0-9]+$/D', $remaining) === 1
            && \preg_match('/^[0-9]+$/D', $reset) === 1
        ) {
            $rateLimit = new RateLimit((int) $limit, (int) $remaining, new \DateTimeImmutable('@'.$reset));
        }

        return new ResponseMeta(
            $this->header('X-Request-Id'),
            $this->header('CF-Ray'),
            $credits !== null && \preg_match('/^-?[0-9]+$/D', $credits) === 1 ? (int) $credits : null,
            $rateLimit,
            $idempotencyKey,
            $replayed,
        );
    }

    /**
     * A strict IMF-fixdate (`Sun, 06 Nov 1994 08:49:37 GMT`) as Unix seconds.
     */
    private static function httpDate(string $value): ?int
    {
        $pattern = '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), [0-9]{2} (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$/D';
        if (\preg_match($pattern, $value) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));

        return $date === false ? null : $date->getTimestamp();
    }
}
