<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

/**
 * Scans JSON text linearly and lets a caller rewrite its number tokens, leaving strings and syntax untouched.
 *
 * @internal
 */
final class JsonText
{
    private function __construct() {}

    /**
     * Rewrite every number token outside JSON strings with the result of `$rewrite`.
     *
     * @param \Closure(string): string $rewrite gets the token text and returns its replacement
     */
    public static function rewrite(string $body, \Closure $rewrite): string
    {
        $length = \strlen($body);
        $out = '';
        $i = 0;
        while ($i < $length) {
            $char = $body[$i];
            if ($char === '"') {
                $end = self::stringEnd($body, $i);
                $out .= \substr($body, $i, $end - $i);
                $i = $end;

                continue;
            }
            if ($char === '-' || self::isDigit($char)) {
                $end = self::numberEnd($body, $i);
                if ($end !== null) {
                    $out .= $rewrite(\substr($body, $i, $end - $i));
                    $i = $end;

                    continue;
                }
            }
            $out .= $char;
            ++$i;
        }

        return $out;
    }

    /**
     * The index after the closing quote of the string that starts at `$start`, or the body end when it has none.
     */
    private static function stringEnd(string $body, int $start): int
    {
        $length = \strlen($body);
        $i = $start + 1;
        while ($i < $length) {
            $char = $body[$i];
            if ($char === '\\') {
                $i += 2;

                continue;
            }
            if ($char === '"') {
                return $i + 1;
            }
            ++$i;
        }

        return $length;
    }

    /**
     * The index after a valid JSON number token at `$start`, or null when no token starts there.
     */
    private static function numberEnd(string $body, int $start): ?int
    {
        $length = \strlen($body);
        $i = $start;
        if ($body[$i] === '-') {
            ++$i;
            if ($i >= $length || !self::isDigit($body[$i])) {
                return null;
            }
        }
        if ($i >= $length) {
            return null;
        }
        if ($body[$i] === '0') {
            ++$i;
        } elseif (self::isDigit($body[$i])) {
            $i = self::digitsEnd($body, $i);
        } else {
            return null;
        }
        $i = self::fractionEnd($body, $i);
        if ($i === null) {
            return null;
        }

        return self::exponentEnd($body, $i);
    }

    /**
     * The index after an optional fraction of a JSON number, or the same index when there is none.
     */
    private static function fractionEnd(string $body, int $i): ?int
    {
        $length = \strlen($body);
        if ($i >= $length || $body[$i] !== '.') {
            return $i;
        }
        $start = $i + 1;
        $end = self::digitsEnd($body, $start);

        return $end === $start ? null : $end;
    }

    /**
     * The index after an optional exponent of a JSON number, or the same index when there is none.
     */
    private static function exponentEnd(string $body, int $i): ?int
    {
        $length = \strlen($body);
        if ($i >= $length || ($body[$i] !== 'e' && $body[$i] !== 'E')) {
            return $i;
        }
        $start = $i + 1;
        if ($start < $length && ($body[$start] === '+' || $body[$start] === '-')) {
            ++$start;
        }
        $end = self::digitsEnd($body, $start);

        return $end === $start ? null : $end;
    }

    /**
     * The index after the run of digits that starts at `$start`.
     */
    private static function digitsEnd(string $body, int $start): int
    {
        $length = \strlen($body);
        $i = $start;
        while ($i < $length && self::isDigit($body[$i])) {
            ++$i;
        }

        return $i;
    }

    /**
     * Whether a byte is an ASCII digit.
     */
    private static function isDigit(string $char): bool
    {
        return $char >= '0' && $char <= '9';
    }
}
