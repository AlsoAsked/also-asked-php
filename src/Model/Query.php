<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

use AlsoAsked\Api\Enum\QueryStatusValue;

/**
 * One term of a search, with its status and its results.
 *
 * Match queries to the terms you sent by `term`, not by position: the API merges terms that are equal after trimming.
 */
final readonly class Query
{
    /**
     * @internal
     *
     * @param list<Result> $results
     */
    public function __construct(
        /**
         * The term as the API stored it.
         *
         * Whitespace and invisible characters at the start and end are removed, so trim your terms before matching them
         * to queries.
         */
        public string $term,
        /** The term's status: compare with `is(QueryStatus::Success)` or use isSuccess(). */
        public QueryStatusValue $status,
        /**
         * True if the region's default language was searched because the search's language had no results.
         *
         * Null without stored results.
         */
        public ?bool $languageFallback,
        /**
         * True if the language's default region was searched because the search's region had no results.
         *
         * Null without stored results.
         */
        public ?bool $regionFallback,
        /**
         * The term's top-level results.
         *
         * The status, not this list, says why it is empty: a term with the status success can still have no results.
         */
        public array $results,
    ) {}

    /**
     * Whether the term's status is success. It can still have an empty results list.
     */
    public function isSuccess(): bool
    {
        return $this->status->value === 'success';
    }

    /**
     * Every result of the term, in pre-order (each result before its children), so one loop prints every question.
     *
     * @return iterable<int, Result>
     */
    public function resultsDepthFirst(): iterable
    {
        $index = 0;
        foreach ($this->results as $result) {
            yield $index++ => $result;

            foreach ($result->resultsDepthFirst() as $descendant) {
                yield $index++ => $descendant;
            }
        }
    }
}
