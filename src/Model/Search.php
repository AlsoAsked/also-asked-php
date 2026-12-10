<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

use AlsoAsked\Api\Enum\LanguageValue;
use AlsoAsked\Api\Enum\RegionValue;
use AlsoAsked\Api\Enum\SearchStatusValue;
use AlsoAsked\Api\Internal\ExcludesMeta;

/**
 * A search with its terms and results, as getSearch(), performSearch(), startSearch() and webhook events return it.
 *
 * A deleted search has `deleted` true, its ID and timestamps, empty queries and null for the rest. Its serialised and
 * JSON forms leave out `meta`. The JSON form is the public properties under their own camelCase names, as
 * `json_encode()` writes them: a date as PHP encodes a `DateTimeImmutable` (`date`, `timezone_type`, `timezone`) and a
 * value object such as the status as `case` and `value`. PHP's `==` compares every property, so two reads of one search
 * are not `==` while their `meta` differs: compare `id` and `updatedAt`.
 */
final readonly class Search implements \JsonSerializable
{
    use ExcludesMeta;

    /** Whether the wire `queries` was non-null, which decides isComplete() for a status this SDK doesn't know. */
    private bool $queriesPresent;

    /**
     * @internal
     *
     * @param list<Query> $queries
     */
    public function __construct(
        /** The search ID. */
        public string $id,
        /** The search's language code, or null for a deleted search. */
        public ?LanguageValue $language,
        /** The search's region code, or null for a deleted search. */
        public ?RegionValue $region,
        /** The point the search was made from, set only when the API returned both a latitude and a longitude. */
        public ?Coordinates $coordinates,
        /** The search's status, or null for a deleted search: use isComplete() to test for a finished search. */
        public ?SearchStatusValue $status,
        /** Whether the search is deleted. */
        public bool $deleted,
        /** The depth of the search (1, 2 or 3), or null for a deleted search. */
        public ?int $depth,
        /**
         * Whether at least one term used results stored for an earlier search; false on the sandbox, null if deleted.
         */
        public ?bool $cached,
        /** When the search was created. */
        public \DateTimeImmutable $createdAt,
        /** When the search last changed; for a deleted search, when it was deleted. */
        public \DateTimeImmutable $updatedAt,
        /** When the oldest stored results the search used were stored, or null. */
        public ?\DateTimeImmutable $cachedAt,
        /**
         * One query per term, which can be fewer than the terms sent.
         *
         * It is empty while the search runs and once it is deleted; isComplete() and isDeleted() say which.
         */
        public array $queries,
        /** The response metadata of the call that returned the search; null for a search from a webhook event. */
        public ?ResponseMeta $meta = null,
        bool $queriesPresent = true,
    ) {
        $this->queriesPresent = $queriesPresent;
    }

    /**
     * Whether the search is complete.
     *
     * Its status is success, no_results or error, or a status this SDK version doesn't know with queries present.
     */
    public function isComplete(): bool
    {
        return match ($this->status?->value) {
            'success', 'no_results', 'error' => true,
            'queueing', 'pending', 'running', 'fetching' => false,
            default => $this->queriesPresent,
        };
    }

    /**
     * The same search with other response metadata.
     *
     * @internal
     */
    public function withMeta(ResponseMeta $meta): self
    {
        return new self(
            $this->id,
            $this->language,
            $this->region,
            $this->coordinates,
            $this->status,
            $this->deleted,
            $this->depth,
            $this->cached,
            $this->createdAt,
            $this->updatedAt,
            $this->cachedAt,
            $this->queries,
            $meta,
            $this->queriesPresent,
        );
    }

    /**
     * Whether the search is deleted.
     */
    public function isDeleted(): bool
    {
        return $this->deleted;
    }

    /**
     * Every result of every term, in pre-order (each result before its children), so one loop prints every question.
     *
     * ```php
     * foreach ($search->resultsDepthFirst() as $result) {
     *     echo $result->question, "\n";
     * }
     * ```
     *
     * @return iterable<int, Result>
     */
    public function resultsDepthFirst(): iterable
    {
        $index = 0;
        foreach ($this->queries as $query) {
            foreach ($query->resultsDepthFirst() as $result) {
                yield $index++ => $result;
            }
        }
    }
}
