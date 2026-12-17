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
    /** The longest `Retry-After` delay, 365 days, to which every delay is clamped before it is used or reported. */
    private const MAX_RETRY_AFTER = 31_536_000.0;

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
     * it never overflows. Both headers accept IMF-fixdate, RFC 850 and asctime; an unusable `Date` counts as absent
     * (CONTRACT.md, "Rate limits").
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
            Headers::integer($this->header('X-AlsoAsked-Credits')),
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
        $limit = Headers::integer($this->header('X-RateLimit-Limit'));
        $remaining = Headers::integer($this->header('X-RateLimit-Remaining'));
        $reset = Headers::integer($this->header('X-RateLimit-Reset'));
        if ($limit === null || $remaining === null || $reset === null) {
            return null;
        }

        try {
            $resetAt = new \DateTimeImmutable('@'.$reset);
        } catch (\Exception) {
            return null;
        }

        return new RateLimit($limit, $remaining, $resetAt);
    }

    /**
     * An ID header's value, or null when it is missing or empty, or holds a comma, as several joined values do.
     */
    private static function identifier(?string $value): ?string
    {
        return $value === null || $value === '' || \str_contains($value, ',') ? null : $value;
    }

    /**
     * An HTTP-date as Unix seconds: IMF-fixdate, RFC 850 or asctime (CONTRACT.md, "Rate limits").
     */
    private static function httpDate(string $value): ?int
    {
        $utc = new \DateTimeZone('UTC');
        $formats = [
            '!D, d M Y H:i:s \G\M\T',
            '!l, d-M-y H:i:s \G\M\T',
            '!D M j H:i:s Y',
        ];
        foreach ($formats as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value, $utc);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                continue;
            }
            $weekday = \strstr($value, ',', true);
            if ($weekday === false) {
                $weekday = \substr($value, 0, 3);
            }
            if (\strcasecmp($date->format(\strlen($weekday) === 3 ? 'D' : 'l'), $weekday) !== 0) {
                continue;
            }

            return $date->getTimestamp();
        }

        return null;
    }
}
