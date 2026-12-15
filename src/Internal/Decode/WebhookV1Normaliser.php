<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

/**
 * Rebuilds a version 1 webhook body as version 1.1.
 *
 * It derives query statuses from their results and positions from the tree, and removes the top-level copies of child
 * results by a multiset subtraction of subtrees.
 *
 * @internal
 */
final class WebhookV1Normaliser
{
    private function __construct() {}

    /**
     * The body of a version 1 webhook as the version 1.1 body of the same search.
     *
     * The server lists version 1 queries only for a search whose status is `success`, and then every one, a partial
     * failure included. For any other status `queries` is null when the wire's is null and empty otherwise.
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
        if ($queries !== null && !Json::isList($queries)) {
            throw new DecodeFailure('queries is not a list');
        }
        $normalised = [];
        foreach ($queries ?? [] as $index => $query) {
            $normalised[] = self::query($query, $index);
        }
        $listed = ($body['status'] ?? null) === 'success';
        $body['queries'] = $queries === null ? null : ($listed ? $normalised : []);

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
     * The root results of a query, each numbered with its position in the tree, without the top-level copies.
     *
     * Removal is a multiset subtraction. The top-level results are taken from the largest subtree down, and among equal
     * sizes from the last listed back. One whose whole subtree a kept root still owes is a copy: it is removed and pays
     * that occurrence. Any other is a root: it is kept and owes each of its strict descendants once. The kept roots
     * stay in their order, and a body without copies keeps every result.
     *
     * @param list<array<array-key, mixed>> $results
     *
     * @return list<array<array-key, mixed>>
     */
    private static function roots(array $results): array
    {
        $order = [];
        foreach ($results as $index => $result) {
            $order[] = [\count(self::descendants($result)), $index, $result];
        }
        \usort($order, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        $owed = [];
        $kept = [];
        foreach ($order as [, $index, $result]) {
            $key = self::canonical($result);
            if (($owed[$key] ?? 0) > 0) {
                --$owed[$key];

                continue;
            }
            $kept[$index] = true;
            foreach (self::descendants($result) as $descendant) {
                $owed[self::canonical($descendant)] = ($owed[self::canonical($descendant)] ?? 0) + 1;
            }
        }

        return self::withPositions(\array_values(\array_intersect_key($results, $kept)), []);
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
