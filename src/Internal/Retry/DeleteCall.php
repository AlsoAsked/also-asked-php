<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Time\CallBounds;

/**
 * The deletion of a search.
 *
 * A typed 404 on a retried attempt may only mean that an earlier one deleted it.
 *
 * @internal
 */
final readonly class DeleteCall extends BaseCall
{
    /**
     * The deletion of a search by its ID.
     */
    public function __construct(string $searchId, Limits $limits, CallBounds $bounds)
    {
        parent::__construct('DELETE', "/search/{$searchId}", "/search/{$searchId}", $limits, $bounds);
    }
}
