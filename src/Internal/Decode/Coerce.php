<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

use AlsoAsked\Api\Enum\LanguageValue;
use AlsoAsked\Api\Enum\RegionValue;
use AlsoAsked\Api\Enum\SearchStatusValue;
use AlsoAsked\Api\Model\Coordinates;

/**
 * The lenient reading of wire values.
 *
 * A missing or mistyped value becomes the type's empty value, and unknown JSON numbers are accepted, as the contract's
 * "Decoding" section states.
 *
 * @internal
 */
final class Coerce
{
    private const EPOCH = '1970-01-01T00:00:00Z';

    private const INT32_MIN = -2_147_483_648;
    private const INT32_MAX = 2_147_483_647;

    private function __construct() {}

    /**
     * A list value as it is, and anything else, a JSON object included, as an empty array.
     *
     * @return array<array-key, mixed>
     */
    public static function listOf(mixed $value): array
    {
        return Json::isList($value) ? $value : [];
    }

    /**
     * A string value as it is, and anything else as an empty string.
     */
    public static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    /**
     * A string value as it is, and anything else as null.
     */
    public static function nullableText(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }

    /**
     * The text of every item of a list, an empty string for an item that isn't a string.
     *
     * @return list<string>
     */
    public static function texts(mixed $value): array
    {
        $texts = [];
        foreach (self::listOf($value) as $item) {
            $texts[] = self::text($item);
        }

        return $texts;
    }

    /**
     * A JSON integer within the given range, and 0 for anything else.
     *
     * A fraction, a float, an out-of-range integer or a value that isn't an integer is 0 as "Decoding" states.
     */
    public static function int(mixed $value, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): int
    {
        return self::nullableInt($value, $min, $max) ?? 0;
    }

    /**
     * The int of every item of a list, 0 for an item that isn't an integral number within the range.
     *
     * @return list<int>
     */
    public static function ints(mixed $value, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): array
    {
        $ints = [];
        foreach (self::listOf($value) as $item) {
            $ints[] = self::int($item, $min, $max);
        }

        return $ints;
    }

    /**
     * An int32 field's value.
     */
    public static function nullableInt32(mixed $value): ?int
    {
        return self::nullableInt($value, self::INT32_MIN, self::INT32_MAX);
    }

    /**
     * An int32 list field's values.
     *
     * @return list<int>
     */
    public static function ints32(mixed $value): array
    {
        return self::ints($value, self::INT32_MIN, self::INT32_MAX);
    }

    /**
     * A JSON integer within the range, and anything else as null.
     */
    public static function nullableInt(mixed $value, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): ?int
    {
        return \is_int($value) ? self::inRange($value, $min, $max) : null;
    }

    /**
     * A boolean value as it is, and anything else as null.
     */
    public static function nullableBool(mixed $value): ?bool
    {
        return \is_bool($value) ? $value : null;
    }

    /**
     * An RFC 3339 date-time with an offset, parsed by PHP's standard parser and returned in UTC.
     *
     * A value without an offset, a date alone, a value the parser rejects or a value that isn't a string is null
     * (CONTRACT.md, "Responses").
     */
    public static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value)) {
            return null;
        }
        foreach (['Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s.uP'] as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                continue;
            }

            return $date->setTimezone(new \DateTimeZone('UTC'));
        }

        return null;
    }

    /**
     * A timestamp string as a UTC date, and the Unix epoch when there is none.
     */
    public static function dateOrEpoch(mixed $value): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');

        return self::date($value) ?? (new \DateTimeImmutable(self::EPOCH, $utc))->setTimezone($utc);
    }

    /**
     * A language code as its value object, or null when the value isn't a string.
     */
    public static function language(mixed $value): ?LanguageValue
    {
        return \is_string($value) ? new LanguageValue($value) : null;
    }

    /**
     * A region code as its value object, or null when the value isn't a string.
     */
    public static function region(mixed $value): ?RegionValue
    {
        return \is_string($value) ? new RegionValue($value) : null;
    }

    /**
     * A search status as its value object, or null when the value isn't a string.
     */
    public static function searchStatus(mixed $value): ?SearchStatusValue
    {
        return \is_string($value) ? new SearchStatusValue($value) : null;
    }

    /**
     * The `latitude` and `longitude` of a search as coordinates, or null unless both are finite numbers.
     *
     * @param array<array-key, mixed> $data
     */
    public static function coordinates(array $data): ?Coordinates
    {
        $latitude = $data['latitude'] ?? null;
        $longitude = $data['longitude'] ?? null;
        $latitude = self::numberAsFloat($latitude);
        $longitude = self::numberAsFloat($longitude);
        if ($latitude === null || $longitude === null) {
            return null;
        }

        return new Coordinates($latitude, $longitude);
    }

    /**
     * A JSON number as a finite float, or null for anything else.
     */
    private static function numberAsFloat(mixed $value): ?float
    {
        if (\is_int($value)) {
            return (float) $value;
        }

        return \is_float($value) && \is_finite($value) ? $value : null;
    }

    /**
     * The value when it lies within the inclusive bounds, else null.
     */
    private static function inRange(int $value, int $min, int $max): ?int
    {
        return $value >= $min && $value <= $max ? $value : null;
    }
}
