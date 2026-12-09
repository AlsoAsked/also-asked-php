<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Error\UnknownOutcome;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;

/**
 * What every call of one search knows and keeps about it: the single owner of the facts that outlive a call, written by
 * the attempts as they happen and read by the next call.
 *
 * @internal
 */
interface SearchLedger
{
    /**
     * The idempotency key of the search, or null when the call only waits for a search that exists.
     */
    public function idempotencyKey(): ?string;

    /**
     * Whether the first POST is sent with `async: true`.
     */
    public function asyncFirst(): bool;

    /**
     * Whether an attempt of the search may have created it.
     */
    public function ambiguous(): bool;

    /**
     * Whether a call gave up waiting for another request to release the key.
     */
    public function conflictBudgetExhausted(): bool;

    /**
     * The search as the last call saw it, or null before any call did.
     */
    public function lastSearch(): ?Search;

    /**
     * The metadata of the last poll, or null before any poll.
     */
    public function lastMeta(): ?ResponseMeta;

    /**
     * The search that may exist, or null while no attempt can have created one.
     */
    public function unknownOutcome(): ?UnknownOutcome;

    /**
     * Note that an attempt of the search may have created it.
     */
    public function markAmbiguous(): void;

    /**
     * Note that a call gave up waiting for another request to release the key.
     */
    public function exhaustConflictBudget(): void;
}
