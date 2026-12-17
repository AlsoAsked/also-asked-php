<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

/**
 * Header lookups over name and value pairs and over a caller's loose header array.
 *
 * It also holds the digits test of numeric header values.
 *
 * @internal
 */
final class Headers
{
    private function __construct() {}

    /**
     * The value of a header that occurs once, matched without regard to case; null when it is missing or repeated.
     *
     * A header that occurs more than once counts as missing, whatever its values (CONTRACT.md, "Responses").
     *
     * @param list<array{string, string}> $headers name and value pairs, in order
     */
    public static function single(array $headers, string $name): ?string
    {
        $found = null;
        foreach ($headers as [$key, $value]) {
            if (\strcasecmp($key, $name) !== 0) {
                continue;
            }
            if ($found !== null) {
                return null;
            }
            $found = $value;
        }

        return $found;
    }

    /**
     * The first value of a header in a header map as web frameworks give it.
     *
     * Each name holds a string or a list of strings. The name is matched without regard to case and the value trimmed
     * of spaces and tabs. The CGI form of the name, as in PHP's `$_SERVER` (`HTTP_X_ALSOASKED_SIGNATURE`), matches too.
     *
     * @param array<array-key, mixed> $headers
     */
    public static function lookup(array $headers, string $name): ?string
    {
        $cgi = 'HTTP_'.\str_replace('-', '_', $name);
        foreach ($headers as $key => $value) {
            if (\is_string($key) && (\strcasecmp($key, $name) === 0 || \strcasecmp($key, $cgi) === 0)) {
                return self::trimmedFirst($value);
            }
        }

        return null;
    }

    /**
     * Whether a header value is a non-empty run of ASCII digits.
     */
    public static function isDigits(string $value): bool
    {
        return \preg_match('/^[0-9]+$/D', $value) === 1;
    }

    /**
     * A header value as a non-negative integer, or null unless it is a run of ASCII digits within PHP's int range.
     */
    public static function integer(?string $value): ?int
    {
        if ($value === null || !self::isDigits($value)) {
            return null;
        }
        $significant = \ltrim($value, '0');
        if ($significant === '') {
            return 0;
        }
        $max = (string) PHP_INT_MAX;
        if (\strlen($significant) > \strlen($max)
            || (\strlen($significant) === \strlen($max) && \strcmp($significant, $max) > 0)
        ) {
            return null;
        }

        return (int) $significant;
    }

    /**
     * A header's value as one string: the first of a list, trimmed of spaces and tabs; null when it is none.
     */
    private static function trimmedFirst(mixed $value): ?string
    {
        if (\is_array($value)) {
            $first = \array_key_first($value);
            $value = $first === null ? null : $value[$first];
        }

        return \is_string($value) ? \trim($value, " \t") : null;
    }
}
