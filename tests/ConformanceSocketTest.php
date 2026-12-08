<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\HttpClients;
use AlsoAsked\Api\Tests\Conformance\MockServer;
use AlsoAsked\Api\Tests\Conformance\Runner;
use AlsoAsked\Api\Tests\Conformance\Support;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scenarios that need a socket, and every other scenario once more, through the mock server on each HTTP stack the
 * SDK supports: Guzzle's curl and stream handlers and Symfony's curl and native clients.
 *
 * @internal
 *
 * @coversNothing
 */
#[CoversNamespace('AlsoAsked\Api')]
final class ConformanceSocketTest extends TestCase
{
    private static ?MockServer $server = null;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$server = new MockServer();
        self::$server->start();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    #[DataProvider('provideScenarioThroughTheMockServerCases')]
    public function testScenarioThroughTheMockServer(string $id, ?string $case, string $http): void
    {
        $result = Runner::run($id, $case, true, self::$server, $http);

        if (\str_starts_with($id, 'controls/')) {
            self::assertSame('failed', $result['status'], "{$id} is a negative control and must fail");

            return;
        }

        if ($result['status'] === 'not-applicable') {
            self::assertSame('symfony-curl', $http, 'Only the scenarios that require a condition can be not applicable');
            self::assertNotSame('', $result['reason'] ?? '');

            return;
        }

        self::assertSame('passed', $result['status'], $result['reason'] ?? '');
    }

    /**
     * @return iterable<string, array{string, null|string, string}>
     */
    public static function provideScenarioThroughTheMockServerCases(): iterable
    {
        if (!\is_file(Support::root().'/scenarios/manifest.json')) {
            return;
        }
        foreach (HttpClients::enabled() as $http) {
            foreach (Support::phpScenarios() as $item) {
                $tags = $item['entry']['tags'];
                if (\in_array('in-process', $tags, true) || \in_array('local', $tags, true)) {
                    continue;
                }
                $key = $item['id'].($item['case'] !== null ? '#'.$item['case'] : '');

                yield "{$http} {$key}" => [$item['id'], $item['case'], $http];
            }
        }
    }
}
