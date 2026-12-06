<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * Ends every method of the signature-only stub until its real body exists.
 *
 * @internal
 */
final class Stub
{
    private function __construct() {}

    /**
     * Throw the stub's one error.
     *
     * @throws \LogicException always
     */
    public static function notImplemented(): never
    {
        throw new \LogicException('Not implemented: signature-only stub');
    }
}
