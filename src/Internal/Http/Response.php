<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Decode\Json;
use AlsoAsked\Api\Model\RateLimit;
use AlsoAsked\Api\Model\ResponseMeta;

/**
 * A complete response: status, headers and the decoded body, with the IDs of the attempts of its call.
 *
 * It parses the body of an error once, when the first caller asks for it.
 *
 * @internal
 */
final class Response
{
    private const MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    /** The longest `Retry-After` delay, 365 days, to which every delay is clamped before it is used or reported. */
    private const MAX_RETRY_AFTER = 31_536_000.0;

    /** The last second of the year 9999, the last date every language formats. */
    private const MAX_RESET = 253_402_300_799;

    private ?ErrorBody $errorBody = null;

    /**
     * @param list<array{string, string}> $headers name and value pairs, in order
     * @param float $arrivedAt Unix seconds when the body was complete, 0 when unknown
     * @param null|string $unsupportedEncoding the `Content-Encoding` still on the response, which leaves the body as
     *                                         received
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        public readonly float $arrivedAt = 0.0,
        public readonly ?string $unsupportedEncoding = null,
    ) {}

    /**
     * The value of a header, matched without regard to case; null when it is missing or occurs more than once.
     */
    public function header(string $name): ?string
    {
        return Headers::single($this->headers, $name);
    }

    /**
     * The `Content-Type` header, or null when there is none or it is empty.
     */
    public function contentType(): ?string
    {
        $value = $this->header('Content-Type');

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * The body read as the JSON of an error.
     */
    public function errorBody(): ErrorBody
    {
        return $this->errorBody ??= ErrorBody::of($this);
    }

    /**
     * The body parsed as JSON, which the SDK refuses when it came in a content encoding it can't decode.
     *
     * @throws DecodeFailure
     */
    public function json(): mixed
    {
        if ($this->unsupportedEncoding !== null) {
            throw new DecodeFailure("no decoder handles Content-Encoding '{$this->unsupportedEncoding}'");
        }

        return Json::parse($this->body);
    }

    /**
     * Seconds to wait from a `Retry-After`: delta seconds, or an HTTP date minus the response's `Date`.
     *
     * Either form is clamped to 0 … 31536000 seconds (365 days), and a run of digits of any length is read as text, so
     * it never overflows. A `Date` that isn't an IMF-fixdate counts as absent (CONTRACT.md, "Rate limits").
     *
     * @param float $now the local clock, used only when the response has no usable `Date`
     */
    public function retryAfter(float $now): ?float
    {
        $value = $this->header('Retry-After');
        if ($value === null) {
            return null;
        }
        if (Headers::isDigits($value)) {
            $significant = \ltrim($value, '0');

            $seconds = \strlen($significant) > 9 ? self::MAX_RETRY_AFTER : (float) $significant;

            return \min(self::MAX_RETRY_AFTER, $seconds);
        }
        $at = self::httpDate($value);
        if ($at === null) {
            return null;
        }
        $dateHeader = $this->header('Date');
        $base = ($dateHeader === null ? null : self::httpDate($dateHeader)) ?? $now;

        return \min(self::MAX_RETRY_AFTER, \max(0.0, $at - $base));
    }

    /**
     * The request ID of the `X-Request-Id` header, or null when it is missing, repeated, empty or holds a comma.
     */
    public function requestId(): ?string
    {
        return self::identifier($this->header('X-Request-Id'));
    }

    /**
     * The Ray ID of the `CF-Ray` header, or null when it is missing, repeated, empty or holds a comma.
     */
    public function rayId(): ?string
    {
        return self::identifier($this->header('CF-Ray'));
    }

    /**
     * The Ray ID an error reports: the usable `CF-Ray` header or a usable 300+ body `ray_id`.
     *
     * A body `ray_id` is a non-empty string without a comma.
     */
    public function observedRayId(): ?string
    {
        $rayId = $this->rayId();
        if ($rayId !== null || $this->status < 300) {
            return $rayId;
        }
        $value = $this->errorBody()->value('ray_id');

        return \is_string($value) ? self::identifier($value) : null;
    }

    /**
     * The metadata the headers carry.
     */
    public function meta(?string $idempotencyKey = null): ResponseMeta
    {
        return new ResponseMeta(
            $this->requestId(),
            $this->rayId(),
            Headers::boundedInteger($this->header('X-AlsoAsked-Credits'), self::MAX_SAFE_INTEGER),
            $this->rateLimit(),
            $idempotencyKey,
            false,
        );
    }

    /**
     * The rate limit of the three `X-RateLimit-*` headers, or null unless all three are numbers.
     */
    private function rateLimit(): ?RateLimit
    {
        $limit = Headers::boundedInteger($this->header('X-RateLimit-Limit'), self::MAX_SAFE_INTEGER);
        $remaining = Headers::boundedInteger($this->header('X-RateLimit-Remaining'), self::MAX_SAFE_INTEGER);
        $reset = Headers::boundedInteger($this->header('X-RateLimit-Reset'), self::MAX_RESET);
        if ($limit === null || $remaining === null || $reset === null) {
            return null;
        }

        return new RateLimit($limit, $remaining, new \DateTimeImmutable('@'.$reset));
    }

    /**
     * An ID header's value, or null when it is missing or empty, or holds a comma, as several joined values do.
     */
    private static function identifier(?string $value): ?string
    {
        return $value === null || $value === '' || \str_contains($value, ',') ? null : $value;
    }

    /**
     * A strict IMF-fixdate (`Sun, 06 Nov 1994 08:49:37 GMT`) as Unix seconds.
     */
    private static function httpDate(string $value): ?int
    {
        $pattern = '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), [0-9]{2} '
            .'(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT$/D';
        if (\preg_match($pattern, $value) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('D, d M Y H:i:s \G\M\T') !== $value) {
            return null;
        }

        return $date->getTimestamp();
    }
}
