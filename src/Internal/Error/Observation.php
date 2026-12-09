<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Model\ResponseMeta;

/**
 * What an error response tells about its call.
 *
 * It holds the metadata, with a Ray ID from the body when no header had one, and the request identity that goes with
 * it.
 *
 * @internal
 */
final readonly class Observation
{
    public function __construct(public ResponseMeta $meta, public RequestIdentity $identity) {}
}
