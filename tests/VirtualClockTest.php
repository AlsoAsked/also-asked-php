<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\Cancelled;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The conformance virtual clock adds timer slack to positive sleeps except one that ends at a wait or deadline bound.
 *
 * @internal
 */
#[CoversNothing]
final class VirtualClockTest extends TestCase
{
    public function testAPositiveSleepGetsTheOverrun(): void
    {
        $clock = new VirtualClock(1_000.0, sleepOverrun: 0.5);
        $clock->sleep(2.0);

        self::assertSame(2.5, $clock->monotonic());
        self::assertSame(1_002.5, $clock->now());
    }

    public function testASleepEndingAtAWaitBoundGetsNoOverrun(): void
    {
        $clock = new VirtualClock(1_000.0, sleepOverrun: 0.5);
        $clock->watchBounds([['args' => ['waitTimeout' => ['seconds' => 10.0]]]]);
        $clock->sleep(10.0);

        self::assertSame(10.0, $clock->monotonic());
    }

    public function testASleepEndingAtADeadlineBoundGetsNoOverrun(): void
    {
        $clock = new VirtualClock(1_000.0, sleepOverrun: 0.5);
        $clock->watchBounds([['args' => ['deadline' => ['seconds' => 3.0]]]]);
        $clock->sleep(3.0);

        self::assertSame(3.0, $clock->monotonic());
    }

    public function testASleepNotEndingAtABoundStillGetsTheOverrun(): void
    {
        $clock = new VirtualClock(1_000.0, sleepOverrun: 0.5);
        $clock->watchBounds([['args' => ['waitTimeout' => ['seconds' => 10.0]]]]);
        $clock->sleep(4.0);

        self::assertSame(4.5, $clock->monotonic());
    }

    public function testACancelAtTheStartOfASleepFiresAtOnceAndIsConsumed(): void
    {
        $clock = new VirtualClock(1_000.0);
        $clock->cancelAt = $clock->monotonic();

        try {
            $clock->sleep(2.0);
            self::fail('The scheduled cancellation fires');
        } catch (Cancelled) {
        }
        self::assertNull($clock->cancelAt);
        self::assertSame(0.0, $clock->monotonic());
        self::assertSame(1_000.0, $clock->now());
        $clock->sleep(2.0);
        self::assertSame(2.0, $clock->monotonic());
    }

    public function testACancelInsideASleepEndsItAtTheCancelPoint(): void
    {
        $clock = new VirtualClock(1_000.0);
        $clock->cancelAt = 1.25;

        try {
            $clock->sleep(2.0);
            self::fail('The scheduled cancellation fires');
        } catch (Cancelled) {
        }
        self::assertNull($clock->cancelAt);
        self::assertSame(1.25, $clock->monotonic());
        self::assertSame(1_001.25, $clock->now());
    }

    public function testACancelAfterASleepLeavesTheSleepAndTheCancelInPlace(): void
    {
        $clock = new VirtualClock(1_000.0);
        $clock->cancelAt = 3.0;
        $clock->sleep(2.0);

        self::assertSame(3.0, $clock->cancelAt);
        self::assertSame(2.0, $clock->monotonic());

        try {
            $clock->sleep(1.0);
            self::fail('The cancellation falls inside the next sleep');
        } catch (Cancelled) {
        }
        self::assertNull($clock->cancelAt);
        self::assertSame(3.0, $clock->monotonic());
    }
}
