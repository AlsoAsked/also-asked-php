<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

/**
 * What to do with one response: send again after a delay, raise its error, or accept it.
 *
 * @internal
 */
final readonly class Action
{
    /**
     * @param float $delay seconds to wait before the next attempt
     * @param bool $ambiguous whether the attempt may have created a search, so that the next one is asynchronous
     * @param bool $conflict whether the wait is for another request that holds the idempotency key
     * @param bool $rateLimited whether the response was a 429
     */
    private function __construct(
        public ActionKind $kind,
        public float $delay = 0.0,
        public bool $ambiguous = false,
        public bool $conflict = false,
        public bool $rateLimited = false,
    ) {}

    /**
     * Accept the response.
     */
    public static function done(): self
    {
        return new self(ActionKind::Done);
    }

    /**
     * Raise the response's error.
     */
    public static function raise(): self
    {
        return new self(ActionKind::Raise);
    }

    /**
     * Send again after a delay, a failure that created nothing.
     */
    public static function retry(float $delay): self
    {
        return new self(ActionKind::Retry, $delay);
    }

    /**
     * Send again after a delay, a failure after which the search may exist.
     */
    public static function retryMaybeCreated(float $delay): self
    {
        return new self(ActionKind::Retry, $delay, ambiguous: true);
    }

    /**
     * Send again after a delay, because another request holds the idempotency key.
     */
    public static function retryConflict(float $delay): self
    {
        return new self(ActionKind::Retry, $delay, ambiguous: true, conflict: true);
    }

    /**
     * Send again after a delay, because the API limited the rate.
     */
    public static function retryRateLimited(float $delay): self
    {
        return new self(ActionKind::Retry, $delay, rateLimited: true);
    }
}
