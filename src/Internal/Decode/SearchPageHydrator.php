<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\SearchPage;
use AlsoAsked\Api\Model\SearchSummary;

/**
 * Builds a SearchPage from the body of `GET /search`, with one SearchSummary for each search of the page.
 *
 * @internal
 */
final class SearchPageHydrator
{
    private function __construct() {}

    /**
     * The page of a decoded body, with a summary of each search.
     *
     * @throws DecodeFailure when the body isn't an object or a search has no ID
     */
    public static function hydrate(mixed $wire, ResponseMeta $meta): SearchPage
    {
        $data = Json::object($wire, 'body is not a JSON object');
        $results = [];
        foreach (Coerce::listOf($data['results'] ?? null) as $item) {
            $results[] = self::summary($item);
        }

        return new SearchPage($results, Coerce::int($data['total'] ?? null), Coerce::int($data['page'] ?? null), $meta);
    }

    /**
     * One search of a page, which has no queries.
     *
     * @throws DecodeFailure
     */
    private static function summary(mixed $wire): SearchSummary
    {
        $data = \is_array($wire) ? $wire : [];
        $id = $data['id'] ?? null;
        if (!\is_string($id)) {
            throw new DecodeFailure('response has no search id');
        }

        return new SearchSummary(
            $id,
            Coerce::language($data['language'] ?? null),
            Coerce::region($data['region'] ?? null),
            Coerce::coordinates($data),
            Coerce::searchStatus($data['status'] ?? null),
            ($data['deleted'] ?? null) === true,
            Coerce::nullableInt($data['depth'] ?? null),
            Coerce::nullableBool($data['cached'] ?? null),
            Coerce::dateOrEpoch($data['created_at'] ?? null),
            Coerce::dateOrEpoch($data['updated_at'] ?? null),
            Coerce::date($data['cached_at'] ?? null),
            Coerce::texts($data['terms'] ?? null),
        );
    }
}
