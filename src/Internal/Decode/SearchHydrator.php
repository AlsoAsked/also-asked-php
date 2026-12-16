<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

use AlsoAsked\Api\Enum\LanguageValue;
use AlsoAsked\Api\Enum\QueryStatusValue;
use AlsoAsked\Api\Enum\RegionValue;
use AlsoAsked\Api\Enum\SearchStatusValue;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\Model\Query;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Result;
use AlsoAsked\Api\Model\Search;

/**
 * Builds a Search from the body of a search call, with its queries and their tree of results.
 *
 * @internal
 */
final class SearchHydrator
{
    private function __construct() {}

    /**
     * The search of a decoded body, with its queries.
     *
     * @param null|ResponseMeta $meta the metadata of the response, or null for a search that came in no response
     *
     * @throws DecodeFailure when the body isn't an object or has no ID
     */
    public static function hydrate(mixed $wire, ?ResponseMeta $meta = null): Search
    {
        $data = Json::object($wire, 'body is not a JSON object');
        $id = $data['id'] ?? null;
        if (!\is_string($id)) {
            throw new DecodeFailure('response has no search id');
        }
        $queries = [];
        foreach (Coerce::listOf($data['queries'] ?? null) as $query) {
            $queries[] = self::query($query);
        }

        return new Search(
            ...self::commonFields($data),
            id: $id,
            queries: $queries,
            meta: $meta,
            queriesPresent: Json::isList($data['queries'] ?? null),
        );
    }

    /**
     * The fields that a search and a summary of it share, as the names of the constructor arguments they fill.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array{
     *     language: null|LanguageValue,
     *     region: null|RegionValue,
     *     coordinates: null|Coordinates,
     *     status: null|SearchStatusValue,
     *     deleted: bool,
     *     depth: null|int,
     *     cached: null|bool,
     *     createdAt: \DateTimeImmutable,
     *     updatedAt: \DateTimeImmutable,
     *     cachedAt: null|\DateTimeImmutable,
     * }
     */
    public static function commonFields(array $data): array
    {
        return [
            'language' => Coerce::language($data['language'] ?? null),
            'region' => Coerce::region($data['region'] ?? null),
            'coordinates' => Coerce::coordinates($data),
            'status' => Coerce::searchStatus($data['status'] ?? null),
            'deleted' => self::isDeleted($data),
            'depth' => Coerce::nullableInt32($data['depth'] ?? null),
            'cached' => Coerce::nullableBool($data['cached'] ?? null),
            'createdAt' => Coerce::dateOrEpoch($data['created_at'] ?? null),
            'updatedAt' => Coerce::dateOrEpoch($data['updated_at'] ?? null),
            'cachedAt' => Coerce::date($data['cached_at'] ?? null),
        ];
    }

    /**
     * Whether a decoded search body says the search is deleted.
     */
    public static function isDeleted(mixed $wire): bool
    {
        return \is_array($wire) && ($wire['deleted'] ?? null) === true;
    }

    /**
     * One query of a search, with its results.
     */
    private static function query(mixed $wire): Query
    {
        $data = \is_array($wire) ? $wire : [];
        $results = [];
        foreach (Coerce::listOf($data['results'] ?? null) as $result) {
            $results[] = self::result($result);
        }

        return new Query(
            Coerce::text($data['term'] ?? null),
            new QueryStatusValue(Coerce::text($data['status'] ?? null)),
            Coerce::nullableBool($data['language_fallback'] ?? null),
            Coerce::nullableBool($data['region_fallback'] ?? null),
            $results,
        );
    }

    /**
     * One result of a query, with its child results.
     */
    private static function result(mixed $wire): Result
    {
        $data = \is_array($wire) ? $wire : [];
        $children = [];
        foreach (Coerce::listOf($data['results'] ?? null) as $child) {
            $children[] = self::result($child);
        }

        return new Result(
            Coerce::text($data['question'] ?? null),
            Coerce::ints32($data['position'] ?? null),
            Coerce::nullableText($data['answer_excerpt'] ?? null),
            Coerce::nullableText($data['answer_href'] ?? null),
            Coerce::nullableText($data['answer_page_title'] ?? null),
            ($data['ai_overview'] ?? null) === true,
            Coerce::texts($data['ai_overview_hrefs'] ?? null),
            Coerce::texts($data['ai_overview_page_titles'] ?? null),
            $children,
        );
    }
}
