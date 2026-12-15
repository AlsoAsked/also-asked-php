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
     * A poll of the search with this ID, whose facts the ledger keeps.
     *
     * @param null|CallBounds $firstAttempt the bounds of the first attempt when they differ from the call's: the
     *                                      deadline alone for the first GET of waitForSearch(), which the wait
     *                                      timeout doesn't cap
     */
    public function __construct(
        private string $pollId,
        Limits $limits,
        CallBounds $bounds,
        private SearchLedger $ledger,
        private ?CallBounds $firstAttempt = null,
    ) {
        $path = '/search/'.\rawurlencode($pollId);
        parent::__construct('GET', $path, $path, $limits, $bounds);
    }

    #[\Override]
    public function firstAttemptBounds(): CallBounds
    {
        return $this->firstAttempt ?? $this->bounds();
    }

    #[\Override]
    public function idempotencyKey(): ?string
    {
        return $this->ledger->idempotencyKey();
    }

    #[\Override]
    public function search(): SearchLedger
    {
        return $this->ledger;
    }

    #[\Override]
    public function searchId(): string
    {
        return $this->pollId;
    }

    #[\Override]
    public function searchKnown(): bool
    {
        // Only performSearch() polls under a key.
        return $this->ledger->idempotencyKey() !== null;
    }

    #[\Override]
    public function waitsOutRateLimit(): bool
    {
        return true;
    }
}
