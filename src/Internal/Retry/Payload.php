<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

/**
 * What one attempt sends besides the common headers: a JSON body with its headers, and the time limit it was given.
 *
 * @internal
 */
final readonly class Payload
{
    /**
     * @param null|string $json the encoded body, or null for a call without one
     * @param array<string, string> $headers the headers the body needs
     * @param float $timeout seconds the attempt may take to the response headers
     */
    public function __construct(public ?string $json, public array $headers, public float $timeout) {}
}
