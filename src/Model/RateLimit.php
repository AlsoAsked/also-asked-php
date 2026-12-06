<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

/**
 * The rate limit from a response's `X-RateLimit-*` headers, set only when all three are present.
 */
final readonly class RateLimit
{
    /**
     * @internal
     */
    public function __construct(
        /** How many requests the window allows. */
        public int $limit,
        /** How many requests are left in the window. */
        public int $remaining,
        /** When the window ends. This is not a time to retry at; a RateLimitException's retryAfter is. */
        public \DateTimeImmutable $resetAt,
    ) {}
}
