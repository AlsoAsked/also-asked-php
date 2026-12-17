<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

/**
 * The wire policy the transports share: header pairs and the guess that a failure was a timeout.
 *
 * @internal
 */
final class Wire
{
    /**
     * A header map of a PSR-7 or Symfony response as name and value pairs, one for each value.
     *
     * @param iterable<array-key, array<array-key, string>|string> $headers a PSR-7 or Symfony header map
     *
     * @return list<array{string, string}>
     */
    public static function pairs(iterable $headers): array
    {
        $pairs = [];
        foreach ($headers as $name => $values) {
            foreach (\is_array($values) ? $values : [$values] as $value) {
                $pairs[] = [(string) $name, $value];
            }
        }

        return $pairs;
    }

    /**
     * Whether a transport failure reports a timeout.
     */
    public static function looksLikeTimeout(\Throwable $failure): bool
    {
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            if (\preg_match('/timed out|timeout|too slow/i', $current->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }
}
