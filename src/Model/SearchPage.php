<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

use AlsoAsked\Api\Internal\ExcludesMeta;

/**
 * One page of the search history, newest first, as listSearches() returns it.
 *
 * Its serialised and JSON forms leave out `meta`. The JSON form is the public properties under their own camelCase
 * names, as `json_encode()` writes them.
 */
final readonly class SearchPage implements \JsonSerializable
{
    use ExcludesMeta;

    /**
     * @internal
     *
     * @param list<SearchSummary> $results
     */
    public function __construct(
        /** The searches on this page. */
        public array $results,
        /** The number of searches in the search history, deleted searches included. */
        public int $total,
        /** The page number. */
        public int $page,
        /** The response metadata; its rateLimit paces a walk through many pages. */
        public ResponseMeta $meta,
    ) {}
}
