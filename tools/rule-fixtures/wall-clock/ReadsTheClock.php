<?php

// expect: A date made without the text to parse reads the clock
// expect: A date made without the text to parse reads the clock
// expect: A date made without the text to parse reads the clock
// expect: A date made without the text to parse reads the clock
// expect: A date made without the text to parse reads the clock
// expect: A date made without the text to parse reads the clock

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\RuleFixture;

final class ReadsTheClock
{
    public function empty(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('NOW');
    }

    public function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today');
    }

    public function relative(): \DateTime
    {
        return new \DateTime('+1 day');
    }

    public function onlyAZone(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(timezone: new \DateTimeZone('UTC'));
    }

    public function named(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(datetime: 'midnight');
    }
}
