<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Internal\Error\RequestIdentity;
use AlsoAsked\Api\Internal\Retry\Completed;
use AlsoAsked\Api\Internal\Retry\SearchContext;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\SearchInputs;

/**
 * The state of one search call, from its POST to the complete search.
 *
 * Only `SearchLifecycle` writes it, from what each call returns; the calls themselves read a `SearchContext` snapshot.
 *
 * @internal
 */
final class SearchState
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
        public readonly ?string $idempotencyKey,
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

    /**
     * The snapshot the next call starts from.
     */
    public function context(): SearchContext
    {
        return new SearchContext(
            $this->idempotencyKey,
            $this->inputs,
            $this->firstSentAt,
            $this->asyncFirst,
            $this->ambiguous,
            $this->conflictBudgetExhausted,
            $this->lastSearch,
            $this->lastMeta,
        );
    }

    /**
     * Keep what a finished call left behind.
     */
    public function record(Completed $done): void
    {
        $this->ambiguous = $done->ambiguous;
        $this->conflictBudgetExhausted = $done->conflictBudgetExhausted;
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

    /**
     * The search as the last call saw it, or null before any call did.
     */
    public function lastSearch(): ?Search
    {
        return $this->lastSearch;
    }

    /**
     * The metadata of the last poll, or null before any poll.
     */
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
