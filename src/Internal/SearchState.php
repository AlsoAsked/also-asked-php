<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\SearchInputs;

/**
 * The state of one search call: its POST and the wait that follows.
 *
 * @internal
 */
final class SearchState
{
    private ?string $searchId = null;
    private bool $ambiguous = false;
    private bool $conflictBudgetExhausted = false;
    private bool $replayed = false;
    private bool $asyncRetry = false;
    private ?Search $lastSearch = null;
    private ?ResponseMeta $lastMeta = null;
    private ?RequestIdentity $lastIdentity = null;

    /**
     * @param ?string $idempotencyKey null when the call only waits for a search that exists
     */
    private function __construct(
        public readonly ?string $idempotencyKey,
        public readonly SearchInputs $inputs,
        public readonly \DateTimeImmutable $firstSentAt,
        private readonly bool $asyncFirst,
    ) {}

    /**
     * The state of a call that sends `POST /search` under `$key`.
     */
    public static function posting(string $key, SearchInputs $inputs, \DateTimeImmutable $now, bool $asyncFirst): self
    {
        return new self($key, $inputs, $now, $asyncFirst);
    }

    /**
     * The state of a call that waits for an existing search.
     */
    public static function waiting(string $searchId, \DateTimeImmutable $now): self
    {
        $state = new self(null, new SearchInputs([], null), $now, false);
        $state->searchId = $searchId;

        return $state;
    }

    public function searchId(): ?string
    {
        return $this->searchId;
    }

    /**
     * The key of a search that may exist, or null while the POST is known not to have been sent through.
     */
    public function ambiguousKey(): ?string
    {
        return $this->ambiguous ? $this->idempotencyKey : null;
    }

    public function markAmbiguous(): void
    {
        $this->ambiguous = true;
    }

    public function markAsyncRetry(): void
    {
        $this->asyncRetry = true;
    }

    public function sendsAsync(): bool
    {
        return $this->asyncRetry || $this->asyncFirst;
    }

    public function conflictBudgetExhausted(): bool
    {
        return $this->conflictBudgetExhausted;
    }

    public function exhaustConflictBudget(): void
    {
        $this->conflictBudgetExhausted = true;
    }

    public function replayed(): bool
    {
        return $this->replayed;
    }

    public function lastSearch(): ?Search
    {
        return $this->lastSearch;
    }

    public function lastMeta(): ?ResponseMeta
    {
        return $this->lastMeta;
    }

    public function lastIdentity(): ?RequestIdentity
    {
        return $this->lastIdentity;
    }

    public function rememberIdentity(RequestIdentity $identity): void
    {
        $this->lastIdentity = $identity;
    }

    /**
     * Keep what an error response told, for the wait timeout that may follow it.
     */
    public function rememberError(ResponseMeta $meta, RequestIdentity $identity): void
    {
        $this->lastMeta = $meta;
        $this->lastIdentity = $identity;
    }

    public function started(Search $search, bool $replayed): void
    {
        $this->searchId = $search->id;
        $this->lastSearch = $search;
        $this->replayed = $replayed;
    }

    public function polled(Search $search, ResponseMeta $meta): void
    {
        $this->lastSearch = $search;
        $this->lastMeta = $meta;
    }
}
