<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Internal\Error\RequestIdentity;
use AlsoAsked\Api\Internal\Error\UnknownOutcome;
use AlsoAsked\Api\Internal\Retry\Completed;
use AlsoAsked\Api\Internal\Retry\SearchLedger;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\SearchInputs;

/**
 * The state of one search call, from its POST to the complete search, and the ledger its attempts write to.
 *
 * The attempts write what outlives them through the ledger methods as they happen, and `SearchLifecycle` writes the
 * rest from what each call returns. It is the only copy of these facts.
 *
 * @internal
 */
final class SearchState implements SearchLedger
{
    private bool $ambiguous = false;
    private bool $conflictBudgetExhausted = false;
    private bool $replayed = false;
    private ?Search $lastSearch = null;
    private ?ResponseMeta $lastMeta = null;
    private ?RequestIdentity $lastIdentity = null;

    /**
     * @param null|string $idempotencyKey null when the call only waits for a search that exists
     * @param SearchInputs $inputs what the call sent, for the exception that asks for the resend
     * @param \DateTimeImmutable $firstSentAt when the first attempt was sent
     * @param bool $asyncFirst whether the first POST is sent with `async: true`
     */
    private function __construct(
        private readonly ?string $idempotencyKey,
        private readonly SearchInputs $inputs,
        private readonly \DateTimeImmutable $firstSentAt,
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
    public static function waiting(\DateTimeImmutable $now): self
    {
        return new self(null, new SearchInputs([], null), $now, false);
    }

    #[\Override]
    public function idempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }

    #[\Override]
    public function asyncFirst(): bool
    {
        return $this->asyncFirst;
    }

    #[\Override]
    public function ambiguous(): bool
    {
        return $this->ambiguous;
    }

    #[\Override]
    public function conflictBudgetExhausted(): bool
    {
        return $this->conflictBudgetExhausted;
    }

    #[\Override]
    public function markAmbiguous(): void
    {
        $this->ambiguous = true;
    }

    #[\Override]
    public function exhaustConflictBudget(): void
    {
        $this->conflictBudgetExhausted = true;
    }

    #[\Override]
    public function unknownOutcome(): ?UnknownOutcome
    {
        if (!$this->ambiguous || $this->idempotencyKey === null) {
            return null;
        }

        return new UnknownOutcome(
            $this->idempotencyKey,
            $this->inputs,
            $this->firstSentAt,
            $this->conflictBudgetExhausted,
        );
    }

    /**
     * Keep who sent the last call that finished.
     */
    public function record(Completed $done): void
    {
        $this->lastIdentity = $done->identity;
    }

    /**
     * Keep the search that a POST answered with, and whether the API replayed it.
     */
    public function started(Search $search, bool $replayed): void
    {
        $this->lastSearch = $search;
        $this->replayed = $replayed;
    }

    /**
     * Keep the search that a poll found, with the metadata of its response.
     */
    public function polled(Search $search, ResponseMeta $meta): void
    {
        $this->lastSearch = $search;
        $this->lastMeta = $meta;
    }

    /**
     * Whether the API replayed the search of the call from an earlier request with the same key.
     */
    public function replayed(): bool
    {
        return $this->replayed;
    }

    #[\Override]
    public function lastSearch(): ?Search
    {
        return $this->lastSearch;
    }

    #[\Override]
    public function lastMeta(): ?ResponseMeta
    {
        return $this->lastMeta;
    }

    /**
     * The IDs and times of the last call, or null before any call finished.
     */
    public function lastIdentity(): ?RequestIdentity
    {
        return $this->lastIdentity;
    }
}
