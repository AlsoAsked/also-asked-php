<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

/**
 * Header lookups over name and value pairs.
 *
 * @internal
 */
final class Headers
{
    private function __construct() {}

    /**
     * The first value of a header, matched without regard to case.
     *
     * @param list<array{string, string}> $headers
     */
    public static function first(array $headers, string $name): ?string
    {
        foreach ($headers as [$key, $value]) {
            if (\strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }
}
