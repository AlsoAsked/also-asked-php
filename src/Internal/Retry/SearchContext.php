<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\SearchInputs;

/**
 * What a call of a search knows about the search when it starts: a snapshot that the search lifecycle takes from its
 * state and that nothing else changes.
 *
 * @internal
 */
final readonly class SearchContext
{
    public function __construct(
        /** Null when the call only waits for a search that exists. */
        public ?string $idempotencyKey,
        public SearchInputs $inputs,
        public \DateTimeImmutable $firstSentAt,
        /** Whether the first POST is sent with `async: true`. */
        public bool $asyncFirst,
        /** Whether an earlier attempt of the search may have created it. */
        public bool $ambiguous,
        /** Whether an earlier call gave up waiting for another request to release the key. */
        public bool $conflictBudgetExhausted,
        /** The search as the last call saw it, or null before any call did. */
        public ?Search $lastSearch,
        /** The metadata of the last poll, or null before any poll. */
        public ?ResponseMeta $lastMeta,
    ) {}
}
