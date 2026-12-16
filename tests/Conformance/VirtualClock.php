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

    /** @var list<float> the wait and deadline bound ends of the calls that have started */
    private array $boundEnds = [];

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

    /**
     * Note where the wait and deadline bounds of the calls about to start end on the monotonic clock.
     *
     * @param list<array<string, mixed>> $calls
     */
    public function watchBounds(array $calls): void
    {
        foreach ($calls as $call) {
            $args = $call['args'] ?? null;
            if (!\is_array($args)) {
                continue;
            }
            foreach (['waitTimeout', 'deadline'] as $name) {
                $value = $args[$name] ?? null;
                $seconds = \is_array($value) ? ($value['seconds'] ?? null) : null;
                if (\is_int($seconds) || \is_float($seconds)) {
                    $this->boundEnds[] = $this->mono + (float) $seconds;
                }
            }
        }
    }

    #[\Override]
    public function sleep(float $seconds): void
    {
        $seconds = \max(0.0, $seconds);
        $endsAtBound = false;
        foreach ($this->boundEnds as $end) {
            if (\abs($this->mono + $seconds - $end) < 1e-9) {
                $endsAtBound = true;

                break;
            }
        }
        if ($seconds > 0.0 && !$endsAtBound) {
            $seconds += $this->sleepOverrun;
        }
        if ($this->cancelAt !== null && $this->mono <= $this->cancelAt && $this->cancelAt <= $this->mono + $seconds) {
            $elapsed = $this->cancelAt - $this->mono;
            $this->wall += $elapsed;
            $this->mono = $this->cancelAt;
            $this->cancelAt = null;

            throw new Cancelled();
        }
        $this->wall += $seconds;
        $this->mono += $seconds;
    }
}
