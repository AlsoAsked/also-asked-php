<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Time;

/**
 * The real clock.
 *
 * @internal
 */
final class SystemClock implements Clock
{
    #[\Override]
    public function now(): float
    {
        return \microtime(true);
    }

    #[\Override]
    public function monotonic(): float
    {
        return \hrtime(true) / 1e9;
    }

    #[\Override]
    public function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            \usleep((int) \ceil($seconds * 1e6));
        }
    }
}
