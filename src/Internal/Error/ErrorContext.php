<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Model\RateLimit;

/**
 * What every error carries from the responses of the call that raised it.
 *
 * @internal
 */
final readonly class ErrorContext
{
    /**
     * @param null|string $requestId the `X-Request-Id` of the response that raised the error, or null
     * @param null|string $rayId the `CF-Ray` of that response, or null
     * @param null|int $credits the credits left, from `X-AlsoAsked-Credits`, or null
     * @param null|RateLimit $rateLimit the rate limit of that response, or null
     * @param null|float|int $retryAfter seconds the response said to wait, or null
     * @param null|string $searchId the search the call is about, or null
     * @param list<string> $requestIds every request ID seen, in order
     * @param list<string> $rayIds every Ray ID seen, in order
     * @param int $attempts how many attempts the call sent
     * @param null|string $idempotencyKey the key the call carried, or null
     * @param bool $searchKnown whether `performSearch()` raised the error once the search existed, which makes it not
     *                          retryable
     */
    public function __construct(
        public ?string $requestId = null,
        public ?string $rayId = null,
        public ?int $credits = null,
        public ?RateLimit $rateLimit = null,
        public float|int|null $retryAfter = null,
        public ?string $searchId = null,
        public array $requestIds = [],
        public array $rayIds = [],
        public int $attempts = 0,
        public ?string $idempotencyKey = null,
        public bool $searchKnown = false,
    ) {}
}
