<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

use AlsoAsked\Api\Enum\LanguageValue;
use AlsoAsked\Api\Enum\RegionValue;
use AlsoAsked\Api\Enum\SearchStatusValue;
use AlsoAsked\Api\Internal\Stub;

/**
 * One search in the search history: its terms and options, without results.
 *
 * The API reference calls this schema `Search`. Call getSearch() with its ID for the results.
 */
final readonly class SearchSummary
{
    /**
     * @internal
     *
     * @param list<string> $terms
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
        /** The search's status, or null for a deleted search. */
        public ?SearchStatusValue $status,
        /** Whether the search is deleted. */
        public bool $deleted,
        /** The depth of the search (1, 2 or 3), or null for a deleted search. */
        public ?int $depth,
        /** Whether at least one term used results stored for an earlier search; false on the sandbox, null if deleted. */
        public ?bool $cached,
        /** When the search was created. */
        public \DateTimeImmutable $createdAt,
        /** When the search last changed; for a deleted search, when it was deleted. */
        public \DateTimeImmutable $updatedAt,
        /** When the oldest stored results the search used were stored, or null. */
        public ?\DateTimeImmutable $cachedAt,
        /** The search's terms as the API stored them; empty for a deleted search. */
        public array $terms,
    ) {}

    /**
     * Whether the search is deleted. iterateSearches() yields deleted searches too.
     */
    public function isDeleted(): bool
    {
        Stub::notImplemented();
    }
}
