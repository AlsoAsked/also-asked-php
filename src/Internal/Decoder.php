<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Enum\EnvironmentValue;
use AlsoAsked\Api\Enum\LanguageValue;
use AlsoAsked\Api\Enum\PlanTypeValue;
use AlsoAsked\Api\Enum\QueryStatusValue;
use AlsoAsked\Api\Enum\RegionValue;
use AlsoAsked\Api\Enum\SearchStatusValue;
use AlsoAsked\Api\Enum\WebhookEventTypeValue;
use AlsoAsked\Api\Enum\WebhookFormatValue;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\Model\FieldError;
use AlsoAsked\Api\Model\Query;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Result;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\Model\SearchPage;
use AlsoAsked\Api\Model\SearchSummary;
use AlsoAsked\Api\Model\WebhookEvent;

/**
 * Hand-written hydration of the wire JSON into the models.
 *
 * Unknown fields are ignored at every level, any JSON number is accepted, and a null list is empty. A body that isn't a
 * JSON object, or has no `id`, fails a decode.
 *
 * @internal
 */
final class Decoder
{
    private const EPOCH = '1970-01-01T00:00:00Z';

    private function __construct() {}

    /**
     * Parse a body as JSON.
     *
     * @throws DecodeFailure
     */
    public static function json(string $body, ?string $unsupportedEncoding = null): mixed
    {
        if ($unsupportedEncoding !== null) {
            throw new DecodeFailure("no decoder handles Content-Encoding '{$unsupportedEncoding}'");
        }
        if ($body === '') {
            throw new DecodeFailure('empty body');
        }
        if (\str_starts_with(\ltrim($body, " \t\r\n"), '[')) {
            throw new DecodeFailure('body is a JSON array, not an object');
        }

        try {
            return \json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new DecodeFailure('body is not JSON: '.$exception->getMessage(), $exception);
        }
    }

    /**
     * @throws DecodeFailure
     */
    public static function account(mixed $wire, ResponseMeta $meta): Account
    {
        $data = self::object($wire, 'body is not a JSON object');
        $id = $data['id'] ?? null;
        if (!\is_string($id)) {
            throw new DecodeFailure('response has no account id');
        }

        return new Account(
            $id,
            self::text($data['name'] ?? null),
            self::text($data['email'] ?? null),
            new PlanTypeValue(self::text($data['plan_type'] ?? null)),
            self::int($data['credits'] ?? null),
            self::int($data['web_credits'] ?? null),
            self::int($data['api_credits'] ?? null),
            self::date($data['credits_reset_at'] ?? null) ?? self::epoch(),
            self::date($data['registered_at'] ?? null) ?? self::epoch(),
            $meta,
        );
    }

    /**
     * @throws DecodeFailure
     */
    public static function page(mixed $wire, ResponseMeta $meta): SearchPage
    {
        $data = self::object($wire, 'body is not a JSON object');
        $results = [];
        foreach (self::list($data['results'] ?? null) as $item) {
            $results[] = self::summary($item);
        }

        return new SearchPage($results, self::int($data['total'] ?? null), self::int($data['page'] ?? null), $meta);
    }

    /**
     * @throws DecodeFailure
     */
    public static function search(mixed $wire, ?ResponseMeta $meta = null): Search
    {
        $data = self::object($wire, 'body is not a JSON object');
        $id = $data['id'] ?? null;
        if (!\is_string($id)) {
            throw new DecodeFailure('response has no search id');
        }
        $queries = [];
        foreach (self::list($data['queries'] ?? null) as $query) {
            $queries[] = self::query($query);
        }

        return new Search(
            $id,
            self::language($data['language'] ?? null),
            self::region($data['region'] ?? null),
            self::coordinates($data),
            self::searchStatus($data['status'] ?? null),
            ($data['deleted'] ?? null) === true,
            self::nullableInt($data['depth'] ?? null),
            self::nullableBool($data['cached'] ?? null),
            self::date($data['created_at'] ?? null) ?? self::epoch(),
            self::date($data['updated_at'] ?? null) ?? self::epoch(),
            self::date($data['cached_at'] ?? null),
            $queries,
            $meta,
            ($data['queries'] ?? null) !== null,
        );
    }

    /**
     * @return list<FieldError>
     */
    public static function fieldErrors(mixed $wire): array
    {
        $errors = [];
        foreach (self::list($wire) as $item) {
            $data = \is_array($item) ? $item : [];
            $field = $data['field'] ?? null;
            $errors[] = new FieldError(\is_string($field) ? $field : null, self::text($data['message'] ?? null));
        }

        return $errors;
    }

    /**
     * Verify nothing: parse an authentic webhook body into an event.
     *
     * @throws DecodeFailure
     */
    public static function webhook(string $raw): WebhookEvent
    {
        $body = self::json($raw);
        if (!\is_array($body) || ($body !== [] && \array_is_list($body))) {
            throw new DecodeFailure('body is not a JSON object');
        }
        $isV1 = !\array_key_exists('event_id', $body);
        if ($isV1) {
            $body = self::normaliseV1($body);
        }
        $search = self::search($body);
        $eventId = $body['event_id'] ?? null;
        $type = $body['event_type'] ?? null;
        $environment = $body['environment'] ?? null;

        return new WebhookEvent(
            $isV1 || !\is_string($eventId) ? null : $eventId,
            new WebhookFormatValue($isV1 ? 'v1' : 'v1.1'),
            !$isV1 && \is_string($type) ? new WebhookEventTypeValue($type) : null,
            !$isV1 && \is_string($environment) ? new EnvironmentValue($environment) : null,
            $search,
        );
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws DecodeFailure
     */
    private static function object(mixed $wire, string $message): array
    {
        if (!\is_array($wire) || ($wire !== [] && \array_is_list($wire))) {
            throw new DecodeFailure($message);
        }

        return $wire;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function list(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    /**
     * A JSON number as an int: a float with a whole value (`110.0`, `1.1e2`) is that int, a fraction is cut, and a
     * value outside the int range stops at its limit; a missing or non-numeric value is 0 as "Decoding" states.
     */
    private static function int(mixed $value): int
    {
        return self::nullableInt($value) ?? 0;
    }

    private static function nullableInt(mixed $value): ?int
    {
        if (\is_int($value)) {
            return $value;
        }
        if (!\is_float($value) || \is_nan($value)) {
            return null;
        }
        if ($value >= 9.223372036854775807E+18) {
            return PHP_INT_MAX;
        }

        return $value <= -9.223372036854775808E+18 ? PHP_INT_MIN : (int) $value;
    }

    private static function nullableBool(mixed $value): ?bool
    {
        return \is_bool($value) ? $value : null;
    }

    private static function nullableText(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }

    private static function epoch(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::EPOCH);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || \preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value) !== 1) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    private static function language(mixed $value): ?LanguageValue
    {
        return \is_string($value) ? new LanguageValue($value) : null;
    }

    private static function region(mixed $value): ?RegionValue
    {
        return \is_string($value) ? new RegionValue($value) : null;
    }

    private static function searchStatus(mixed $value): ?SearchStatusValue
    {
        return \is_string($value) ? new SearchStatusValue($value) : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function coordinates(array $data): ?Coordinates
    {
        $latitude = $data['latitude'] ?? null;
        $longitude = $data['longitude'] ?? null;
        if ((!\is_int($latitude) && !\is_float($latitude)) || (!\is_int($longitude) && !\is_float($longitude))) {
            return null;
        }

        return new Coordinates((float) $latitude, (float) $longitude);
    }

    /**
     * @throws DecodeFailure
     */
    private static function summary(mixed $wire): SearchSummary
    {
        $data = \is_array($wire) ? $wire : [];
        $id = $data['id'] ?? null;
        if (!\is_string($id)) {
            throw new DecodeFailure('response has no search id');
        }
        $terms = [];
        foreach (self::list($data['terms'] ?? null) as $term) {
            $terms[] = self::text($term);
        }

        return new SearchSummary(
            $id,
            self::language($data['language'] ?? null),
            self::region($data['region'] ?? null),
            self::coordinates($data),
            self::searchStatus($data['status'] ?? null),
            ($data['deleted'] ?? null) === true,
            self::nullableInt($data['depth'] ?? null),
            self::nullableBool($data['cached'] ?? null),
            self::date($data['created_at'] ?? null) ?? self::epoch(),
            self::date($data['updated_at'] ?? null) ?? self::epoch(),
            self::date($data['cached_at'] ?? null),
            $terms,
        );
    }

    private static function query(mixed $wire): Query
    {
        $data = \is_array($wire) ? $wire : [];
        $results = [];
        foreach (self::list($data['results'] ?? null) as $result) {
            $results[] = self::result($result);
        }

        return new Query(
            self::text($data['term'] ?? null),
            new QueryStatusValue(self::text($data['status'] ?? null)),
            self::nullableBool($data['language_fallback'] ?? null),
            self::nullableBool($data['region_fallback'] ?? null),
            $results,
        );
    }

    private static function result(mixed $wire): Result
    {
        $data = \is_array($wire) ? $wire : [];
        $position = [];
        foreach (self::list($data['position'] ?? null) as $number) {
            $position[] = self::int($number);
        }
        $hrefs = [];
        foreach (self::list($data['ai_overview_hrefs'] ?? null) as $href) {
            $hrefs[] = self::text($href);
        }
        $titles = [];
        foreach (self::list($data['ai_overview_page_titles'] ?? null) as $title) {
            $titles[] = self::text($title);
        }
        $children = [];
        foreach (self::list($data['results'] ?? null) as $child) {
            $children[] = self::result($child);
        }

        return new Result(
            self::text($data['question'] ?? null),
            $position,
            self::nullableText($data['answer_excerpt'] ?? null),
            self::nullableText($data['answer_href'] ?? null),
            self::nullableText($data['answer_page_title'] ?? null),
            ($data['ai_overview'] ?? null) === true,
            $hrefs,
            $titles,
            $children,
        );
    }

    /**
     * Rebuild a v1 webhook body as v1.1: query statuses from their results, positions from the tree and the top-level
     * copies of child results removed by comparing subtrees.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>
     *
     * @throws DecodeFailure
     */
    private static function normaliseV1(array $body): array
    {
        $queries = $body['queries'] ?? null;
        if ($queries !== null && !\is_array($queries)) {
            throw new DecodeFailure('queries is not a list');
        }
        $normalised = [];
        $allSuccess = true;
        foreach ($queries ?? [] as $index => $query) {
            if (!\is_array($query) || ($query !== [] && \array_is_list($query))) {
                throw new DecodeFailure("queries[{$index}] is not an object");
            }
            $results = self::checkedResults($query['results'] ?? null, "queries[{$index}].results");
            $roots = self::v1Roots($results);
            $query['status'] = $roots === [] ? null : 'success';
            $query['results'] = $roots;
            $allSuccess = $allSuccess && $roots !== [];
            $normalised[] = $query;
        }
        $whole = ($body['status'] ?? null) === 'success' && $normalised !== [] && $allSuccess;
        $body['queries'] = $whole ? $normalised : ($queries === null ? null : []);

        return $body;
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws DecodeFailure
     */
    private static function checkedResults(mixed $value, string $where): array
    {
        if ($value === null) {
            return [];
        }
        if (!\is_array($value) || ($value !== [] && !\array_is_list($value))) {
            throw new DecodeFailure("{$where} is not a list");
        }
        $checked = [];
        foreach ($value as $index => $item) {
            if (!\is_array($item) || ($item !== [] && \array_is_list($item))) {
                throw new DecodeFailure("{$where}[{$index}] is not an object");
            }
            self::checkedResults($item['results'] ?? null, "{$where}[{$index}].results");
            $checked[] = $item;
        }

        return $checked;
    }

    /**
     * @param list<array<array-key, mixed>> $results
     *
     * @return list<array<array-key, mixed>>
     */
    private static function v1Roots(array $results): array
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
     * @param array<array-key, mixed> $result
     *
     * @return list<array<array-key, mixed>>
     */
    private static function descendants(array $result): array
    {
        $out = [];
        foreach (self::list($result['results'] ?? null) as $child) {
            if (\is_array($child)) {
                $out[] = $child;
                \array_push($out, ...self::descendants($child));
            }
        }

        return $out;
    }

    /**
     * @param list<array<array-key, mixed>> $results
     * @param list<int>                     $parent
     *
     * @return list<array<array-key, mixed>>
     */
    private static function withPositions(array $results, array $parent): array
    {
        $out = [];
        foreach ($results as $index => $result) {
            $position = [...$parent, $index + 1];
            $children = [];
            foreach (self::list($result['results'] ?? null) as $child) {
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

    private static function canonical(mixed $value): string
    {
        if (\is_array($value)) {
            if (!\array_is_list($value)) {
                \ksort($value);
            }
            $value = \array_map(static fn (mixed $item): string => self::canonical($item), $value);

            $encoded = \json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded === false ? '' : $encoded;
        }
        $encoded = \json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? '' : $encoded;
    }
}
