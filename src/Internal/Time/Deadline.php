<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Time;

/**
 * An optional overall bound on a monotonic clock.
 *
 * @internal
 */
final class Deadline
{
    private readonly ?float $end;

    /**
     * A bound on a clock that starts now.
     *
     * @param null|float $seconds how long the bound lasts from now, or null for no bound
     */
    public function __construct(private readonly Clock $clock, ?float $seconds)
    {
        $this->end = $seconds === null ? null : $clock->monotonic() + \max(0.0, $seconds);
    }

    /**
     * Seconds left, or null when there is no bound.
     */
    public function remaining(): ?float
    {
        if ($this->end === null) {
            return null;
        }

        return \max(0.0, $this->end - $this->clock->monotonic());
    }

    /**
     * Whether the bound is set and has run out.
     */
    public function expired(): bool
    {
        $remaining = $this->remaining();

        return $remaining !== null && $remaining <= 0.0;
    }
}
