<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\KeySeam;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The conformance key seam: real UUIDs through the SDK when a scenario lists no keys, listed keys and overflow tracking
 * when it does.
 *
 * @internal
 */
#[CoversNothing]
final class KeySeamTest extends TestCase
{
    public function testAPresentKeyListInstallsAMakerThatReturnsItsKeysInOrder(): void
    {
        $seam = new KeySeam(['key-1', 'key-2']);
        $maker = $seam->maker();
        self::assertNotNull($maker);
        self::assertSame('key-1', $maker());
        self::assertSame('key-2', $maker());
        self::assertSame([], $seam->failures());
    }

    public function testAMakerOverABrokenKeyListFails(): void
    {
        $seam = new KeySeam(['key-1']);
        $maker = $seam->maker();
        self::assertNotNull($maker);
        self::assertSame('key-1', $maker());
        self::assertSame('overflow-key-0002', $maker());
        self::assertSame(['the SDK asked for 2 keys, but the scenario lists 1'], $seam->failures());
    }

    public function testAnEmptyKeyListStillInstallsAMakerAndFailsOnTheFirstKey(): void
    {
        $seam = new KeySeam([]);
        $maker = $seam->maker();
        self::assertNotNull($maker);
        self::assertSame('overflow-key-0001', $maker());
        self::assertSame(['the SDK asked for 1 keys, but the scenario lists 0'], $seam->failures());
    }

    public function testAnAbsentKeyListInstallsNoMaker(): void
    {
        $seam = new KeySeam(null);
        self::assertNull($seam->maker());
        self::assertSame([], $seam->failures());
    }
}
