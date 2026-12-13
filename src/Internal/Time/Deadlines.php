<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Time;

use AlsoAsked\Api\Exception\InvalidArgumentException;

/**
 * Turns a caller's `deadline` argument into seconds and bounds on the client's clock.
 *
 * @internal
 */
final readonly class Deadlines
{
    public function __construct(private Clock $clock) {}

    /**
     * The seconds a deadline argument stands for from now, or null when there is none.
     *
     * @throws InvalidArgumentException
     */
    public function seconds(\DateTimeInterface|float|int|null $deadline): ?float
    {
        if ($deadline === null) {
            return null;
        }
        if ($deadline instanceof \DateTimeInterface) {
            $micros = (int) $deadline->format('u');

            return \max(0.0, $deadline->getTimestamp() - $this->clock->now() + $micros / 1_000_000);
        }
        if (!\is_finite($deadline) || $deadline < 0) {
            throw new InvalidArgumentException(
                'deadline must be a finite number of seconds, at least zero, or a point in time.',
                'deadline',
            );
        }

        return (float) $deadline;
    }

    /**
     * The seconds of a wait timeout, which must be a finite number of at least zero.
     *
     * @throws InvalidArgumentException
     */
    public function waitSeconds(float|int $waitTimeout): float
    {
        if (!\is_finite($waitTimeout) || $waitTimeout < 0) {
            throw new InvalidArgumentException(
                'waitTimeout must be a finite number of seconds, at least zero.',
                'waitTimeout',
            );
        }

        return (float) $waitTimeout;
    }

    /**
     * The client's clock, which the bounds and the sleeps of a call share.
     */
    public function clock(): Clock
    {
        return $this->clock;
    }

    /**
     * The bound that a deadline argument sets on the client's clock.
     *
     * @throws InvalidArgumentException
     */
    public function bound(\DateTimeInterface|float|int|null $deadline): Deadline
    {
        return new Deadline($this->clock, $this->seconds($deadline));
    }
}
