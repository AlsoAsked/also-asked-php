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

        try {
            return \json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new DecodeFailure('body is not JSON: '.$exception->getMessage(), $exception);
        }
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
}
