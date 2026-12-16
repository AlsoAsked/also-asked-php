<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\Checker;
use AlsoAsked\Api\Tests\Conformance\Support;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The central observation checker's reference matcher agrees with the corpus's checker vectors.
 *
 * @internal
 */
#[CoversNothing]
final class CheckerVectorsTest extends TestCase
{
    public function testTheCentralCheckerAgreesWithTheCheckerVectors(): void
    {
        if (!Support::present()) {
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }

        self::assertSame([], Checker::checkerVectorProblems());
    }
}
