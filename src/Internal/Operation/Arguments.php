<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Exception\InvalidArgumentException;

/**
 * Checks the arguments that name a search or a call: a search ID and an idempotency key.
 *
 * @internal
 */
final class Arguments
{
    private const KEY_PATTERN = '/^[\x21\x23-\x2B\x2D-\x5B\x5D-\x7E]{1,255}$/D';

    private function __construct() {}

    /**
     * A search ID, which must be safe to put in a path, as the path segment.
     *
     * @throws InvalidArgumentException
     */
    public static function searchId(string $searchId): string
    {
        if (\preg_match('/^[A-Za-z0-9]+$/D', $searchId) !== 1) {
            throw new InvalidArgumentException(
                'searchId must be a non-empty run of ASCII letters and digits.',
                'searchId',
            );
        }

        return \rawurlencode($searchId);
    }

    /**
     * An idempotency key, which must be 1 to 255 visible ASCII characters without the characters the API refuses.
     *
     * @throws InvalidArgumentException
     */
    public static function idempotencyKey(string $key): string
    {
        if (\preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException(
                'idempotencyKey must be 1 to 255 visible ASCII characters, '
                .'with no space, double quote, comma, backslash, CR or LF.',
                'idempotencyKey',
            );
        }

        return $key;
    }
}
