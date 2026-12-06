<?php

declare(strict_types=1);

namespace AlsoAsked\Api;

/**
 * The version 1 client, which version 2 replaces: create() throws with a pointer to UPGRADE.md.
 *
 * @deprecated use AlsoAskedClient; see UPGRADE.md
 */
final class Client
{
    private function __construct() {}

    /**
     * Throw a LogicException that points to UPGRADE.md, so version 1 code fails with an upgrade message.
     *
     * @throws \LogicException always
     */
    public static function create(mixed ...$arguments): never
    {
        throw new \LogicException(
            'AlsoAsked\Api\Client is the version 1 client, which version 2 of alsoasked/also-asked-php replaces. Use '
            .'AlsoAsked\Api\AlsoAskedClient: see https://github.com/AlsoAsked/also-asked-php/blob/main/UPGRADE.md.',
        );
    }
}
