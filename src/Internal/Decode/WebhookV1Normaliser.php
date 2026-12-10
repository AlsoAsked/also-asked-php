<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

/**
 * Rebuilds a version 1 webhook body as version 1.1.
 *
 * It derives query statuses from their results and positions from the tree, and removes the top-level copies of child
 * results by comparing subtrees.
 *
 * @internal
 */
final class WebhookV1Normaliser
{
    private function __construct() {}

    /**
     * The body of a version 1 webhook as the version 1.1 body of the same search.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>
     *
     * @throws DecodeFailure
     */
    public static function normalise(array $body): array
    {
        $queries = $body['queries'] ?? null;
        if ($queries !== null && !\is_array($queries)) {
            throw new DecodeFailure('queries is not a list');
        }
        $normalised = [];
        $allSuccess = true;
        foreach ($queries ?? [] as $index => $query) {
            $converted = self::query($query, $index);
            $allSuccess = $allSuccess && ($converted['status'] ?? null) !== null;
            $normalised[] = $converted;
        }
        $whole = ($body['status'] ?? null) === 'success' && $normalised !== [] && $allSuccess;
        $body['queries'] = $whole ? $normalised : ($queries === null ? null : []);

        return $body;
    }

    /**
     * One query with its status taken from its results and its results replaced by the roots of their tree.
     *
     * @return array<array-key, mixed>
     *
     * @throws DecodeFailure
     */
    private static function query(mixed $query, int|string $index): array
    {
        $query = Json::object($query, "queries[{$index}] is not an object");
        $roots = self::roots(self::checkedResults($query['results'] ?? null, "queries[{$index}].results"));
        $query['status'] = $roots === [] ? null : 'success';
        $query['results'] = $roots;

        return $query;
    }

    /**
     * The results of a query as a list of objects, each with a list of objects as its own results.
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws DecodeFailure
     */
    private static function checkedResults(mixed $value, string $where): array
    {
        if ($value === null) {
            return [];
        }
        if (!Json::isList($value)) {
            throw new DecodeFailure("{$where} is not a list");
        }
        $checked = [];
        foreach ($value as $index => $item) {
            $item = Json::object($item, "{$where}[{$index}] is not an object");
            self::checkedResults($item['results'] ?? null, "{$where}[{$index}].results");
            $checked[] = $item;
        }

        return $checked;
    }

    /**
     * The results that no other result holds, each numbered with its position in the tree.
     *
     * @param list<array<array-key, mixed>> $results
     *
     * @return list<array<array-key, mixed>>
     */
    private static function roots(array $results): array
    {
        $nested = [];
        foreach ($results as $result) {
            foreach (self::descendants($result) as $descendant) {
                $nested[self::canonical($descendant)] = true;
            }
        }
        $roots = [];
        foreach ($results as $result) {
            if (!isset($nested[self::canonical($result)])) {
                $roots[] = $result;
            }
        }

        return self::withPositions($roots, []);
    }

    /**
     * Every result below a result, at any depth.
     *
     * @param array<array-key, mixed> $result
     *
     * @return list<array<array-key, mixed>>
     */
    private static function descendants(array $result): array
    {
        $out = [];
        foreach (Coerce::listOf($result['results'] ?? null) as $child) {
            if (\is_array($child)) {
                $out[] = $child;
                \array_push($out, ...self::descendants($child));
            }
        }

        return $out;
    }

    /**
     * The results with `position` set from their place in the tree, their own results numbered the same way.
     *
     * @param list<array<array-key, mixed>> $results
     * @param list<int> $parent the position of the result that holds them
     *
     * @return list<array<array-key, mixed>>
     */
    private static function withPositions(array $results, array $parent): array
    {
        $out = [];
        foreach ($results as $index => $result) {
            $position = [...$parent, $index + 1];
            $children = [];
            foreach (Coerce::listOf($result['results'] ?? null) as $child) {
                if (\is_array($child)) {
                    $children[] = $child;
                }
            }
            $result['position'] = $position;
            $result['results'] = self::withPositions($children, $position);
            $out[] = $result;
        }

        return $out;
    }

    /**
     * A JSON text of a value with its object keys sorted, which two equal subtrees share.
     */
    private static function canonical(mixed $value): string
    {
        $encoded = \json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? '' : $encoded;
    }

    /**
     * A value with the keys of every object sorted.
     */
    private static function sorted(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        if (!\array_is_list($value)) {
            \ksort($value);
        }

        return \array_map(self::sorted(...), $value);
    }
}
