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
        /** The total limit of the attempt, including the response body, in seconds. */
        public float $requestTimeout,
        /** The longest gap without body bytes after the response headers, in seconds. */
        public float $bodyInactivityLimit,
    ) {}
}
