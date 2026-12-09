<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Error\CallFacts;
use AlsoAsked\Api\Internal\Error\RequestIdentity;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Model\ResponseMeta;

/**
 * A call that ended in a success: the final response, its metadata and who sent it, with the attempts it took.
 *
 * @internal
 */
final readonly class Completed
{
    /**
     * @param bool $ambiguous whether an attempt of the search may have created it, including those of earlier calls
     * @param bool $conflictBudgetExhausted whether the call gave up waiting for another request to release its key
     */
    public function __construct(
        public Response $response,
        public ResponseMeta $meta,
        public RequestIdentity $identity,
        public int $attempts,
        public bool $ambiguous = false,
        public bool $conflictBudgetExhausted = false,
    ) {}

    /**
     * What the error factory needs to know of the call, for an error about its result.
     *
     * @param null|string $key the idempotency key the call carried
     * @param null|string $searchId the search the error is about
     */
    public function facts(?string $key, ?string $searchId): CallFacts
    {
        return new CallFacts($this->identity, $this->attempts, $key, $searchId, null, null);
    }
}
