<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\SearchInputs;

/**
 * The mutable state of one search call: its POST and the wait that follows.
 *
 * @internal
 */
final class SearchState
{
    public ?string $searchId = null;
    public bool $ambiguous = false;
    public bool $conflictSeen = false;
    public bool $conflictBudgetExhausted = false;
    public bool $replayed = false;
    public ?Search $lastSearch = null;
    public ?ResponseMeta $lastMeta = null;
    public ?RequestIdentity $lastIdentity = null;
    public bool $asyncFirst = false;
    public bool $asyncRetry = false;

    public function __construct(
        public readonly string $idempotencyKey,
        public readonly SearchInputs $inputs,
        public readonly \DateTimeImmutable $firstSentAt,
    ) {}
}
