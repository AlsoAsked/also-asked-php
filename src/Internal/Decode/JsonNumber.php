<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

/**
 * A JSON number token kept as its exact source text so integrality and range are judged before any float rounding.
 *
 * Decimal and exponent forms, and integers outside PHP's int range, use this marker. Small integers stay normal ints.
 *
 * @internal
 */
final readonly class JsonNumber
{
    /** A JSON number token as its parts: sign, digits, fraction and exponent. */
    private const NUMBER_PATTERN = '/^(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/D';

    /**
     * Keep the source text of a JSON number token.
     */
    public function __construct(public string $text) {}

    /**
     * The number as a finite PHP float, or null when it is not finite.
     */
    public function asFloat(): ?float
    {
        $value = (float) $this->text;

        return \is_finite($value) ? $value : null;
    }

    /**
     * The number as an int when its exact mathematical value is integral and within the bounds.
     */
    public function asInt(int $min, int $max): ?int
    {
        $parts = self::parts($this->text);
        if ($parts === null) {
            return null;
        }
        [$negative, $digits, $scale] = $parts;
        $normalized = self::normalize($digits, $scale);
        if ($normalized === null) {
            return null;
        }
        [$digits, $scale] = $normalized;
        $magnitude = $digits.\str_repeat('0', $scale);
        $value = $negative ? self::negativeInt($magnitude) : self::positiveInt($magnitude);

        return $value !== null && $value >= $min && $value <= $max ? $value : null;
    }

    /**
     * Split a JSON number token into its sign, significant digits and decimal scale.
     *
     * @return null|array{bool, string, int}
     */
    private static function parts(string $text): ?array
    {
        if (\preg_match(self::NUMBER_PATTERN, $text, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        $fraction = (string) $match[3];

        return [$match[1] === '-', $match[2].$fraction, self::exponent($match[4]) - \strlen($fraction)];
    }

    /**
     * The digits and non-negative scale of an integral value, or null when a fraction remains.
     *
     * @return null|array{string, int}
     */
    private static function normalize(string $digits, int $scale): ?array
    {
        $digits = \ltrim($digits, '0');
        if ($digits === '') {
            return ['0', 0];
        }
        while ($scale < 0 && \str_ends_with($digits, '0')) {
            $digits = \substr($digits, 0, -1);
            ++$scale;
        }
        if ($scale < 0 || \strlen($digits) + $scale > 19) {
            return null;
        }

        return [$digits, $scale];
    }

    /**
     * The integer value of an exponent token, clamped so an enormous exponent cannot overflow.
     */
    private static function exponent(?string $text): int
    {
        if ($text === null) {
            return 0;
        }
        $negative = \str_starts_with($text, '-');
        $digits = \ltrim(\ltrim($text, '+-'), '0');
        if ($digits === '') {
            return 0;
        }
        if (\strlen($digits) > 6) {
            return $negative ? -1_000_000 : 1_000_000;
        }

        return ($negative ? -1 : 1) * (int) $digits;
    }

    /**
     * A positive int from a magnitude within the int64 range, or null when it is outside.
     */
    private static function positiveInt(string $magnitude): ?int
    {
        return self::fits($magnitude, '9223372036854775807') ? (int) $magnitude : null;
    }

    /**
     * A negative int from a magnitude within the int64 range, or null when it is outside.
     */
    private static function negativeInt(string $magnitude): ?int
    {
        return self::fits($magnitude, '9223372036854775808') ? (int) ('-'.$magnitude) : null;
    }

    /**
     * Whether a decimal magnitude fits the given maximum.
     */
    private static function fits(string $magnitude, string $max): bool
    {
        return \strlen($magnitude) < 19
            || (\strlen($magnitude) === 19 && \strcmp($magnitude, $max) <= 0);
    }
}
