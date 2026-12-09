<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\Error\ErrorContext;

/**
 * The rate limit was reached (`rate_limit_exceeded`, or any 429) and the wait was longer than maxRetryWait.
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
    ) {
        parent::__construct($message, 429, $type, true, $context);
    }
}
