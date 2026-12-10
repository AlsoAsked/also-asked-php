<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

/**
 * One People Also Ask question, its answer and its child results.
 */
final readonly class Result
{
    /**
     * @internal
     *
     * @param list<int> $position
     * @param list<string> $aiOverviewHrefs
     * @param list<string> $aiOverviewPageTitles
     * @param list<Result> $results
     */
    public function __construct(
        /** The question. */
        public string $question,
        /**
         * The path from the top-level results to this result.
         *
         * Each number starts at 1: `[3, 1]` is the first child of the third.
         */
        public array $position,
        /** The answer text Google showed, or null. */
        public ?string $answerExcerpt,
        /** The URL of the page the answer came from, or null. */
        public ?string $answerHref,
        /** The title of the page the answer came from, or null. */
        public ?string $answerPageTitle,
        /** Whether the answer is an AI overview, which Google generates from more than one web page. */
        public bool $aiOverview,
        /** The URLs of the AI overview's sources; empty when the answer isn't an AI overview. */
        public array $aiOverviewHrefs,
        /** The page titles of the AI overview's sources; empty when the answer isn't an AI overview. */
        public array $aiOverviewPageTitles,
        /** The child results: the questions Google showed after this one was opened. */
        public array $results,
    ) {}

    /**
     * This result's child results and all their descendants, in pre-order (each result before its children).
     *
     * @return iterable<int, Result>
     */
    public function resultsDepthFirst(): iterable
    {
        $index = 0;
        foreach ($this->results as $child) {
            yield $index++ => $child;

            foreach ($child->resultsDepthFirst() as $descendant) {
                yield $index++ => $descendant;
            }
        }
    }
}
