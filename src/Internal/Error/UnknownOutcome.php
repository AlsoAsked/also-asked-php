<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\SearchInputs;

/**
 * A search that may exist: the key it was sent under, what was sent and when, so that an error can ask for the resend.
 *
 * @internal
 */
final readonly class UnknownOutcome
{
    /**
     * @param string $key the idempotency key of the search
     * @param \DateTimeImmutable $firstSentAt when the first attempt was sent, which starts the 24 hours the key is kept
     */
    public function __construct(
        public string $key,
        public SearchInputs $inputs,
        public \DateTimeImmutable $firstSentAt,
    ) {}
}
