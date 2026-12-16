<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\KeySeam;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The conformance key seam: real UUIDs through the SDK when a scenario lists no keys, listed keys and an asked count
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
        self::assertSame(2, $seam->asked());
    }

    public function testAMakerOverABrokenKeyListOverflows(): void
    {
        $seam = new KeySeam(['key-1']);
        $maker = $seam->maker();
        self::assertNotNull($maker);
        self::assertSame('key-1', $maker());
        self::assertSame('overflow-key-0002', $maker());
        self::assertSame(2, $seam->asked());
    }

    public function testAnEmptyKeyListStillInstallsAMakerAndOverflowsOnTheFirstKey(): void
    {
        $seam = new KeySeam([]);
        $maker = $seam->maker();
        self::assertNotNull($maker);
        self::assertSame('overflow-key-0001', $maker());
        self::assertSame(1, $seam->asked());
    }

    public function testAnAbsentKeyListInstallsNoMaker(): void
    {
        $seam = new KeySeam(null);
        self::assertNull($seam->maker());
        self::assertSame(0, $seam->asked());
    }
}
