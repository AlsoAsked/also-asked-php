<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Client;
use AlsoAsked\Api\Enum\SearchStatus;
use AlsoAsked\Api\Enum\SearchStatusValue;
use AlsoAsked\Api\Exception\ConfigurationException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The signature-only stub: constructing a client fails with the stub's error, and the v1 client points to UPGRADE.md.
 *
 * @internal
 */
#[CoversNothing]
final class StubTest extends TestCase
{
    /**
     * @throws ConfigurationException
     */
    public function testTheClientIsAStub(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Not implemented: signature-only stub');

        new AlsoAskedClient('aa-sandbox-example');
    }

    public function testTheV1ClientPointsToTheUpgradeGuide(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('UPGRADE.md');

        Client::create(); // @phpstan-ignore staticMethod.deprecatedClass (the test calls the v1 shim on purpose)
    }

    public function testAValueObjectKeepsAnUnknownValue(): void
    {
        $known = new SearchStatusValue('no_results');
        $unknown = new SearchStatusValue('archived');

        self::assertSame(SearchStatus::NoResults, $known->case);
        self::assertSame('archived', $unknown->value);
        self::assertNull($unknown->case);
    }
}
