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
     * A JSON number as an int.
     *
     * A float with a whole value (`110.0`, `1.1e2`) is that int, a fraction is cut, and a value outside the int range
     * stops at its limit; a missing or non-numeric value is 0 as "Decoding" states.
     */
    public static function int(mixed $value): int
    {
        return self::nullableInt($value) ?? 0;
    }

    /**
     * The int of every item of a list, 0 for an item that isn't a number.
     *
     * @return list<int>
     */
    public static function ints(mixed $value): array
    {
        $ints = [];
        foreach (self::listOf($value) as $item) {
            $ints[] = self::int($item);
        }

        return $ints;
    }

    /**
     * A JSON number as an int, as int() reads it, and a missing or non-numeric value as null.
     */
    public static function nullableInt(mixed $value): ?int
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

    /**
     * A boolean value as it is, and anything else as null.
     */
    public static function nullableBool(mixed $value): ?bool
    {
        return \is_bool($value) ? $value : null;
    }

    /**
     * An RFC 3339 date-time with `Z` or a numeric offset as a UTC date, or null for anything else.
     *
     * `T` and `Z` may be lower case, and a fraction of any length is truncated to microseconds. A zone-less value, a
     * date alone, another format, a date or time that doesn't exist and a value that isn't a string are null
     * (CONTRACT.md, "Responses").
     */
    public static function date(mixed $value): ?\DateTimeImmutable
    {
        $pattern = '/^([0-9]{4})-([0-9]{2})-([0-9]{2})[Tt]([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.([0-9]+))?'
            .'(?:[Zz]|([+-])([0-9]{2}):([0-9]{2}))$/D';
        if (!\is_string($value) || \preg_match($pattern, $value, $part, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        [, $year, $month, $day, $hour, $minute, $second, $fraction, $sign, $offsetHours, $offsetMinutes] = $part;
        $fields = [$year, $month, $day, $hour, $minute, $second, $offsetHours ?? '0', $offsetMinutes ?? '0'];
        if (!self::exists(\array_map(\intval(...), $fields))) {
            return null;
        }
        $offset = $sign === null || $offsetHours === null || $offsetMinutes === null
            ? '+00:00'
            : "{$sign}{$offsetHours}:{$offsetMinutes}";
        $micros = \substr(\str_pad($fraction ?? '', 6, '0'), 0, 6);
        // Every field was checked above, so the text always parses.
        $date = new \DateTimeImmutable("{$year}-{$month}-{$day}T{$hour}:{$minute}:{$second}.{$micros}{$offset}");
        $utc = $date->setTimezone(new \DateTimeZone('UTC'));
        $utcYear = (int) $utc->format('Y');

        return $utcYear >= 1 && $utcYear <= 9999 ? $utc : null;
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
     * The `latitude` and `longitude` of a search as coordinates, or null unless both are numbers.
     *
     * @param array<array-key, mixed> $data
     */
    public static function coordinates(array $data): ?Coordinates
    {
        $latitude = $data['latitude'] ?? null;
        $longitude = $data['longitude'] ?? null;
        if ((!\is_int($latitude) && !\is_float($latitude)) || (!\is_int($longitude) && !\is_float($longitude))) {
            return null;
        }

        return new Coordinates((float) $latitude, (float) $longitude);
    }

    /**
     * Whether the date, the time of day and the offset of a matched RFC 3339 date-time exist.
     *
     * The fields are the year, month, day, hour, minute and second, then the offset's hours and minutes.
     *
     * @param array{int, int, int, int, int, int, int, int} $fields
     */
    private static function exists(array $fields): bool
    {
        [$year, $month, $day, $hour, $minute, $second, $offsetHours, $offsetMinutes] = $fields;

        return \checkdate($month, $day, $year)
            && $hour <= 23
            && $minute <= 59
            && $second <= 59
            && $offsetHours <= 23
            && $offsetMinutes <= 59;
    }
}
