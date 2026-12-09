<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Time;

/**
 * The time seam: wall-clock seconds, a monotonic clock and a sleep, replaced by the conformance runner.
 *
 * @internal
 */
interface Clock
{
    /** Seconds since the Unix epoch, with a fraction. */
    public function now(): float;

    /** Seconds on a monotonic clock. */
    public function monotonic(): float;

    /** Block for the given seconds. */
    public function sleep(float $seconds): void;
}
