<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Model\ResponseMeta;

/**
 * What the error factory needs to know of a call that failed.
 *
 * It is a snapshot of the call's identity, attempts and keys that the retry layer takes, so that the errors never read
 * the retry state themselves.
 *
 * @internal
 */
final readonly class CallFacts
{
    /**
     * @param RequestIdentity $identity the request and Ray IDs seen and the times of the call
     * @param int $attempts how many attempts the call sent
     * @param null|string $idempotencyKey the key the call carries, or null when it has none
     * @param null|string $searchId the search the call is about, or null when it names none
     * @param null|int $resumePage the history page a rate-limit error of the call carries
     * @param null|UnknownOutcome $unknownOutcome set when a search may exist because of the call
     * @param null|ResponseMeta $lastMeta the metadata of the request's last response, or null when none came
     * @param null|float $lastRetryAfter the seconds that response's `Retry-After` gave, or null
     * @param bool $searchKnown whether the call is `performSearch()` polling the search its POST created
     */
    public function __construct(
        public RequestIdentity $identity,
        public int $attempts,
        public ?string $idempotencyKey,
        public ?string $searchId,
        public ?int $resumePage,
        public ?UnknownOutcome $unknownOutcome,
        public ?ResponseMeta $lastMeta = null,
        public ?float $lastRetryAfter = null,
        public bool $searchKnown = false,
    ) {}

    /**
     * The same facts with another identity, for an error whose Ray ID came from its body.
     */
    public function withIdentity(RequestIdentity $identity): self
    {
        return new self(
            $identity,
            $this->attempts,
            $this->idempotencyKey,
            $this->searchId,
            $this->resumePage,
            $this->unknownOutcome,
            $this->lastMeta,
            $this->lastRetryAfter,
            $this->searchKnown,
        );
    }

    /**
     * What every error of the call carries, with the metadata and `Retry-After` of the response that raised it.
     *
     * An error without a response of its own, such as a timeout after an answered attempt, takes them from the
     * request's last response. The request ID is the response's, or else the last one the call saw.
     *
     * @param null|float $retryAfter seconds the response said to wait, or null
     */
    public function context(?ResponseMeta $meta, ?float $retryAfter): ErrorContext
    {
        return new ErrorContext(
            ($meta ?? $this->lastMeta)->requestId ?? $this->identity->lastRequestId(),
            ($meta ?? $this->lastMeta)?->rayId,
            ($meta ?? $this->lastMeta)?->credits,
            ($meta ?? $this->lastMeta)?->rateLimit,
            $meta === null ? $this->lastRetryAfter : $retryAfter,
            $this->searchId,
            $this->identity->requestIds,
            $this->identity->rayIds,
            $this->attempts,
            $this->idempotencyKey,
            $this->searchKnown,
        );
    }
}
