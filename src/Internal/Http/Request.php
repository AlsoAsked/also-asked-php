<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

/**
 * One attempt to send: the absolute URL, the headers and the limits the transport must hold.
 *
 * @internal
 */
final readonly class Request
{
    /**
     * @param array<string, string> $headers the request headers
     * @param null|string $body the JSON body, or null for a request without one
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public ?string $body,
        /** The time-to-headers limit of the attempt, in seconds. */
        public float $timeToHeaders,
        /** The longest gap without body bytes, in seconds. */
        public float $bodyInactivityLimit,
        /** The time left to the call's deadline or wait timeout, or null when neither is set. */
        public ?float $totalLimit,
    ) {}
}
