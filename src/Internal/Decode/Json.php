<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

/**
 * Parses a body as JSON and tells objects from lists, which PHP decodes to the same array type.
 *
 * @internal
 */
final class Json
{
    private function __construct() {}

    /**
     * Parse a body as JSON, refusing what the SDK never decodes: an empty body or an array.
     *
     * @throws DecodeFailure
     */
    public static function parse(string $body): mixed
    {
        if ($body === '') {
            throw new DecodeFailure('empty body');
        }
        if (\str_starts_with(\ltrim($body, " \t\r\n"), '[')) {
            throw new DecodeFailure('body is a JSON array, not an object');
        }

        $numbers = [];
        $encoded = self::encodeNumbers($body, $numbers);

        try {
            $decoded = \json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new DecodeFailure('body is not JSON: '.$exception->getMessage(), $exception);
        }

        return self::restoreNumbers($decoded, $numbers);
    }

    /**
     * Whether a decoded value is a JSON object: an array that isn't a non-empty list.
     *
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    public static function isObject(mixed $value): bool
    {
        return \is_array($value) && ($value === [] || !\array_is_list($value));
    }

    /**
     * Whether a decoded value is a JSON array: a list, or the empty array.
     *
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    public static function isList(mixed $value): bool
    {
        return \is_array($value) && ($value === [] || \array_is_list($value));
    }

    /**
     * A decoded value that has to be a JSON object.
     *
     * @param string $message what the failure says when the value is not an object
     *
     * @return array<array-key, mixed>
     *
     * @throws DecodeFailure
     */
    public static function object(mixed $value, string $message): array
    {
        if (!self::isObject($value)) {
            throw new DecodeFailure($message);
        }

        return $value;
    }

    /**
     * Replace decimal, exponent and out-of-range integer tokens with placeholder strings before decoding.
     *
     * @param array<string, string> $numbers
     */
    private static function encodeNumbers(string $body, array &$numbers): string
    {
        $prefix = "\x00".\bin2hex(\random_bytes(8)).':';

        return JsonText::rewrite($body, static function (string $token) use (&$numbers, $prefix): string {
            if (!self::preserveNumber($token)) {
                return $token;
            }
            $placeholder = $prefix.\count($numbers);
            $numbers[$placeholder] = $token;

            return \json_encode($placeholder, JSON_THROW_ON_ERROR);
        });
    }

    /**
     * Whether a number token needs its exact text kept.
     */
    private static function preserveNumber(string $token): bool
    {
        if (\str_contains($token, '.') || \str_contains($token, 'e') || \str_contains($token, 'E')) {
            return true;
        }
        $negative = $token[0] === '-';
        $digits = $negative ? \substr($token, 1) : $token;
        $max = $negative ? '9223372036854775808' : '9223372036854775807';

        return \strlen($digits) > 19
            || (\strlen($digits) === 19 && \strcmp($digits, $max) > 0);
    }

    /**
     * Put JsonNumber markers back where the decoded placeholder strings are.
     *
     * @param array<string, string> $numbers
     */
    private static function restoreNumbers(mixed $value, array $numbers): mixed
    {
        if (\is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = self::restoreNumbers($item, $numbers);
            }

            return $out;
        }
        if (\is_string($value) && \array_key_exists($value, $numbers)) {
            return new JsonNumber($numbers[$value]);
        }

        return $value;
    }
}
