<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\Runner;
use AlsoAsked\Api\Tests\Conformance\Support;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every vector of `webhooks/vectors/`, whether or not a scenario names it, through `Webhooks::verify()`.
 *
 * @internal
 */
#[CoversNothing]
final class WebhookVectorsTest extends TestCase
{
    #[DataProvider('provideTheVectorVerifiesAsItExpectsCases')]
    public function testTheVectorVerifiesAsItExpects(string $name): void
    {
        $result = Runner::vector($name);

        if ($result['status'] === 'not-applicable') {
            self::markTestSkipped($result['reason'] ?? 'not applicable');
        }

        self::assertSame('passed', $result['status'], $result['reason'] ?? '');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTheVectorVerifiesAsItExpectsCases(): iterable
    {
        if (!Support::present()) {
            return;
        }
        foreach (Support::vectorNames() as $name) {
            yield $name => [$name];
        }
    }
}
