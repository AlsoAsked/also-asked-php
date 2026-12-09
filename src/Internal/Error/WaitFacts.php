<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;

/**
 * What the wait-timeout error knows of the call that gave up: the last it saw of the search and of the responses.
 *
 * @internal
 */
final readonly class WaitFacts
{
    /**
     * @param null|string $key the idempotency key of the call, or null when it only waited
     * @param null|Search $lastSearch the search as the last poll saw it
     * @param null|RequestIdentity $identity the IDs and times of the last request, or null when none was sent
     * @param null|ResponseMeta $meta the metadata of the last response
     * @param null|float $retryAfter seconds the last response said to wait
     * @param int $attempts how many attempts the last call sent
     */
    public function __construct(
        public ?string $key,
        public ?Search $lastSearch,
        public ?RequestIdentity $identity,
        public ?ResponseMeta $meta,
        public ?float $retryAfter,
        public int $attempts,
    ) {}

    /**
     * What every error of the call carries, for the search it waited for.
     */
    public function context(string $searchId): ErrorContext
    {
        return new ErrorContext(
            $this->meta?->requestId,
            $this->meta?->rayId,
            $this->meta?->credits,
            $this->meta?->rateLimit,
            $this->retryAfter,
            $searchId,
            $this->identity->requestIds ?? [],
            $this->identity->rayIds ?? [],
            $this->attempts,
            $this->key,
        );
    }
}
