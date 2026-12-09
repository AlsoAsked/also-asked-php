<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Time;

/**
 * The bounds a call answers to.
 *
 * They are the caller's deadline, the wait timeout and, for a conflict wait, the conflict budget. Any of them that is
 * set limits the call; the nearest one counts.
 *
 * @internal
 */
final readonly class CallBounds
{
    /**
     * @param list<Deadline> $deadlines the bounds that are set
     */
    private function __construct(private array $deadlines) {}

    /**
     * The bounds of the given deadlines, leaving out those that are null.
     */
    public static function of(?Deadline ...$deadlines): self
    {
        return new self(
            \array_values(\array_filter($deadlines, static fn (?Deadline $deadline): bool => $deadline !== null)),
        );
    }

    /**
     * The same bounds with one more, which may be null.
     */
    public function with(?Deadline $extra): self
    {
        return self::of(...$this->deadlines, ...[$extra]);
    }

    /**
     * The least time left among the bounds, or null when none is set.
     */
    public function remaining(): ?float
    {
        $least = null;
        foreach ($this->deadlines as $deadline) {
            $remaining = $deadline->remaining();
            if ($remaining !== null && ($least === null || $remaining < $least)) {
                $least = $remaining;
            }
        }

        return $least;
    }

    /**
     * Whether any bound has run out.
     */
    public function expired(): bool
    {
        foreach ($this->deadlines as $deadline) {
            if ($deadline->expired()) {
                return true;
            }
        }

        return false;
    }

    /**
     * A time to sleep cut at the time left.
     */
    public function cut(float $seconds): float
    {
        $remaining = $this->remaining();

        return $remaining === null ? $seconds : \min($seconds, $remaining);
    }

    /**
     * A sleep cut at the earliest bound, and whether a bound cut it short.
     *
     * @return array{0: float, 1: bool} the seconds to sleep and whether the bound ended the wait
     */
    public function boundedDelay(float $delay): array
    {
        $remaining = $this->remaining();
        if ($remaining === null || $delay < $remaining) {
            return [$delay, false];
        }

        return [\max(0.0, $remaining), true];
    }
}
