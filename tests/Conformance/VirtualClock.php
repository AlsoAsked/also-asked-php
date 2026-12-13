<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\Internal\Time\Clock;

/**
 * Virtual time for the conformance runner: sleeping advances the clock and never blocks. A scheduled cancellation
 * interrupts the sleep it falls in.
 */
final class VirtualClock implements Clock
{
    public ?float $cancelAt = null;

    private float $mono = 0.0;

    public function __construct(
        private float $wall,
        public readonly float $serverOffset = 0.0,
        public readonly float $start = 0.0,
        private readonly float $sleepOverrun = 0.0,
    ) {}

    #[\Override]
    public function now(): float
    {
        return $this->wall;
    }

    #[\Override]
    public function monotonic(): float
    {
        return $this->mono;
    }

    #[\Override]
    public function sleep(float $seconds): void
    {
        $seconds = \max(0.0, $seconds);
        if ($this->cancelAt !== null && $this->mono < $this->cancelAt && $this->cancelAt <= $this->mono + $seconds) {
            $elapsed = $this->cancelAt - $this->mono;
            $this->wall += $elapsed;
            $this->mono = $this->cancelAt;
            $this->cancelAt = null;

            throw new Cancelled();
        }
        $late = $seconds > 0.0 ? $this->sleepOverrun : 0.0;
        $this->wall += $seconds + $late;
        $this->mono += $seconds + $late;
    }
}
