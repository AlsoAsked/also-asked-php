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
     * @throws InvalidArgumentException
     */
    public function seconds(\DateTimeInterface|float|int|null $deadline): ?float
    {
        if ($deadline === null) {
            return null;
        }
        if ($deadline instanceof \DateTimeInterface) {
            return \max(0.0, (float) $deadline->format('U.u') - $this->clock->now());
        }
        if (!\is_finite($deadline) || $deadline < 0) {
            throw new InvalidArgumentException('deadline must be a finite number of seconds, at least zero, or a point in time.', 'deadline');
        }

        return (float) $deadline;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function bound(\DateTimeInterface|float|int|null $deadline): Deadline
    {
        return new Deadline($this->clock, $this->seconds($deadline));
    }

    public function now(): \DateTimeImmutable
    {
        $moment = \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $this->clock->now()));

        return ($moment === false ? new \DateTimeImmutable() : $moment)->setTimezone(new \DateTimeZone('UTC'));
    }
}
