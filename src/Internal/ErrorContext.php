<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Model\RateLimit;

/**
 * What every error carries from the responses of the call that raised it.
 *
 * @internal
 */
final readonly class ErrorContext
{
    /**
     * @param list<string>   $requestIds every request ID seen, in order
     * @param list<string>   $rayIds     every Ray ID seen, in order
     * @param null|float|int $retryAfter seconds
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
    ) {}
}
