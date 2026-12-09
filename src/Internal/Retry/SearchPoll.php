<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Time\CallBounds;

/**
 * One poll of a search that is being waited for. A 429 is waited out, because the search already exists.
 *
 * @internal
 */
final readonly class SearchPoll extends BaseCall
{
    /**
     * A poll of the search with this ID, which belongs to the call that holds the context.
     */
    public function __construct(
        private string $pollId,
        Limits $limits,
        CallBounds $bounds,
        private SearchContext $context,
    ) {
        parent::__construct('GET', "/search/{$pollId}", "/search/{$pollId}", $limits, $bounds);
    }

    #[\Override]
    public function idempotencyKey(): ?string
    {
        return $this->context->idempotencyKey;
    }

    #[\Override]
    public function search(): SearchContext
    {
        return $this->context;
    }

    #[\Override]
    public function searchId(): string
    {
        return $this->pollId;
    }

    #[\Override]
    public function waitsOutRateLimit(): bool
    {
        return true;
    }
}
