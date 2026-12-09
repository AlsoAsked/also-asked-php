<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

use AlsoAsked\Api\Model\ResponseMeta;

/**
 * Copies of response metadata with one thing set from elsewhere than the headers.
 *
 * That is the Ray ID of the body, or the idempotency key and whether the API replayed the search.
 *
 * @internal
 */
final class MetaCopy
{
    private function __construct() {}

    /**
     * The metadata with a Ray ID.
     */
    public static function withRayId(ResponseMeta $meta, string $rayId): ResponseMeta
    {
        return new ResponseMeta(
            $meta->requestId,
            $rayId,
            $meta->credits,
            $meta->rateLimit,
            $meta->idempotencyKey,
            $meta->replayed,
        );
    }

    /**
     * The metadata with the idempotency key of the call and whether the API replayed the search.
     */
    public static function withKey(ResponseMeta $meta, string $key, bool $replayed): ResponseMeta
    {
        return new ResponseMeta($meta->requestId, $meta->rayId, $meta->credits, $meta->rateLimit, $key, $replayed);
    }
}
