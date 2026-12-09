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

    public function expired(): bool
    {
        $remaining = $this->remaining();

        return $remaining !== null && $remaining <= 0.0;
    }

    /**
     * The least time left among the given bounds, or null when none is set.
     *
     * @param array<null|self> $bounds
     */
    public static function least(array $bounds): ?float
    {
        $least = null;
        foreach ($bounds as $bound) {
            $remaining = $bound?->remaining();
            if ($remaining !== null && ($least === null || $remaining < $least)) {
                $least = $remaining;
            }
        }

        return $least;
    }
}
