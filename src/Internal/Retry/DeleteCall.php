<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Time\CallBounds;

/**
 * The deletion of a search.
 *
 * A 404 on a retried attempt may only mean that an earlier one deleted it, which a read of the search confirms.
 *
 * @internal
 */
final readonly class DeleteCall extends BaseCall
{
    /**
     * The deletion of a search by its ID.
     */
    public function __construct(private string $searchId, Limits $limits, CallBounds $bounds)
    {
        parent::__construct('DELETE', "/search/{$searchId}", "/search/{$searchId}", $limits, $bounds);
    }

    #[\Override]
    public function confirmation(float $timeout): Call
    {
        $limits = Limits::forConfirmation($timeout, $this->limits()->maxRetries, $this->limits()->maxRetryWait);

        return new GetCall("/search/{$this->searchId}", "/search/{$this->searchId}", $limits, $this->bounds());
    }
}
