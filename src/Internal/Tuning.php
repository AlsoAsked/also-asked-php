<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use Psr\Log\LoggerInterface;

/**
 * The numeric and text options of a client as the caller gave them, before Config checks them.
 *
 * @internal
 */
final readonly class Tuning
{
    /**
     * @param null|float|int $requestTimeout total seconds one attempt may take, including its body, or null for the
     *                                       client default
     * @param int $maxRetries retries after no response, a 5xx or a 429
     * @param float|int $maxRetryWait the longest 429 Retry-After to sleep before a retry, in seconds
     * @param null|string $userAgentSuffix text added to the User-Agent, or null for none
     * @param null|LoggerInterface $logger receives one debug diagnostic per request attempt, retry or response, or null
     *                                     for none
     */
    public function __construct(
        public float|int|null $requestTimeout,
        public int $maxRetries,
        public float|int $maxRetryWait,
        public ?string $userAgentSuffix,
        public ?LoggerInterface $logger = null,
    ) {}
}
