<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

/**
 * The reply of one attempt, with a body that is read in chunks.
 *
 * @internal
 */
final readonly class Reply
{
    /**
     * @param list<array{string, string}> $headers name and value pairs, in order, with their casing
     */
    public function __construct(
        public int $status,
        public array $headers,
        public BodyStream $body,
    ) {}

    /**
     * The first value of a header, matched without regard to case.
     */
    public function header(string $name): ?string
    {
        return Headers::first($this->headers, $name);
    }
}
