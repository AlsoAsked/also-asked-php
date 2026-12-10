<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\Error\ErrorContext;

/**
 * The rate limit was reached and the SDK stopped waiting.
 *
 * The cause is a 429 (`rate_limit_exceeded` or untyped) whose `Retry-After` is longer than maxRetryWait, a 429 that
 * outlasted maxRetries, or, from a poll, a 429 that outlasted the wait timeout or deadline.
 *
 * retryAfter says how long to wait, in seconds.
 */
final class RateLimitException extends ApiException
{
    /**
     * @internal
     */
    public function __construct(
        string $message,
        ?string $type,
        ErrorContext $context,
        /** The page to resume iterateSearches() from, for an error it threw. */
        public readonly ?int $page = null,
        int $statusCode = 429,
    ) {
        parent::__construct($message, $statusCode, $type, true, $context);
    }
}
