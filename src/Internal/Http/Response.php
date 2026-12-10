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
    private ?ErrorBody $errorBody = null;

    /**
     * @param list<array{string, string}> $headers name and value pairs, in order
     * @param float $arrivedAt Unix seconds when the body was complete, 0 when unknown
     * @param null|string $unsupportedEncoding the `Content-Encoding` the SDK can't decode, which leaves the body as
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
     * The first value of a header, matched without regard to case.
     */
    public function header(string $name): ?string
    {
        return Headers::first($this->headers, $name);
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
     * @param float $now the local clock, used only when the response has no `Date`
     */
    public function retryAfter(float $now): ?float
    {
        $value = $this->header('Retry-After');
        if ($value === null) {
            return null;
        }
        if (Headers::isDigits($value)) {
            return (float) $value;
        }
        $base = $now;
        $dateHeader = $this->header('Date');
        if ($dateHeader !== null) {
            $parsedDate = self::httpDate($dateHeader);
            if ($parsedDate === null) {
                return null;
            }
            $base = (float) $parsedDate;
        }
        $at = self::httpDate($value);

        return $at === null ? null : \max(0.0, $at - $base);
    }

    /**
     * The metadata the headers carry.
     */
    public function meta(?string $idempotencyKey = null): ResponseMeta
    {
        $credits = $this->header('X-AlsoAsked-Credits');

        return new ResponseMeta(
            $this->header('X-Request-Id'),
            $this->header('CF-Ray'),
            $credits !== null && \preg_match('/^-?[0-9]+$/D', $credits) === 1 ? (int) $credits : null,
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
        $limit = $this->header('X-RateLimit-Limit');
        $remaining = $this->header('X-RateLimit-Remaining');
        $reset = $this->header('X-RateLimit-Reset');
        if ($limit === null || $remaining === null || $reset === null) {
            return null;
        }
        if (!Headers::isDigits($limit) || !Headers::isDigits($remaining) || !Headers::isDigits($reset)) {
            return null;
        }
        if (\strlen($limit) > 18 || \strlen($remaining) > 18 || \strlen($reset) > 11) {
            return null;
        }

        return new RateLimit((int) $limit, (int) $remaining, new \DateTimeImmutable('@'.$reset));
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
