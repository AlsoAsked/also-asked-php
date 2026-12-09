<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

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
    public function __construct(
        public Response $response,
        public ResponseMeta $meta,
        public RequestIdentity $identity,
        public int $attempts,
        /** Whether an attempt of the search may have created it, including those of earlier calls. */
        public bool $ambiguous = false,
        public bool $conflictBudgetExhausted = false,
    ) {}
}
