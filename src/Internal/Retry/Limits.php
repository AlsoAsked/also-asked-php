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
     * @param float $requestTimeout seconds one attempt may take to the response headers
     * @param bool $timeoutIsDefault whether the timeout is the SDK's default, which an asynchronous POST shortens
     * @param int $maxRetries how many retries the call may spend
     * @param float $maxRetryWait the longest 429 Retry-After the call sleeps, in seconds
     */
    public function __construct(
        public float $requestTimeout,
        public bool $timeoutIsDefault,
        public int $maxRetries,
        public float $maxRetryWait,
    ) {}

    /**
     * The limits of the GET that confirms a deletion: `$timeout` seconds, and the retries and Retry-After cap of a GET.
     */
    public static function forConfirmation(float $timeout, int $maxRetries, float $maxRetryWait): self
    {
        return new self($timeout, false, $maxRetries, $maxRetryWait);
    }

    /**
     * The same limits with the request timeout cut to `$seconds`.
     */
    public function cappedAt(?float $seconds): self
    {
        return new self(
            \min($this->requestTimeout, $seconds ?? INF),
            $this->timeoutIsDefault,
            $this->maxRetries,
            $this->maxRetryWait,
        );
    }
}
