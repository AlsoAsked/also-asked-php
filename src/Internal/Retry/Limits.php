<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

/**
 * The time and retry limits of one call.
 *
 * @internal
 */
final readonly class Limits
{
    /**
     * @param float $requestTimeout total seconds one attempt may take, including the response body
     * @param int $maxRetries how many retries the call may spend
     * @param float $maxRetryWait the longest 429 Retry-After the call sleeps, in seconds
     */
    public function __construct(
        public float $requestTimeout,
        public int $maxRetries,
        public float $maxRetryWait,
    ) {}

    /**
     * The same limits with the request timeout cut to `$seconds`.
     */
    public function cappedAt(?float $seconds): self
    {
        return new self(
            \min($this->requestTimeout, $seconds ?? INF),
            $this->maxRetries,
            $this->maxRetryWait,
        );
    }
}
