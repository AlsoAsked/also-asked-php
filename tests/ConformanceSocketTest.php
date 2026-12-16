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
 * SDK supports: Guzzle's curl and stream handlers, Symfony's curl and native clients and a Symfony client wrapped as
 * `Psr18Client`.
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
        if (!Support::present()) {
            return;
        }
        self::$server = new MockServer();
        self::$server->start();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    public function testTheProxyScenarioRecordsTheExpandedProxyUrl(): void
    {
        if (!Support::present()) {
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }
        self::assertNotNull(self::$server);
        $result = Runner::run('wire/proxy-connect', null, true, self::$server, 'guzzle-curl');

        self::assertSame('passed', $result['status'], $result['reason'] ?? '');
        self::assertSame('HTTPS_PROXY was used by guzzle-curl', $result['note'] ?? null);
    }

    #[DataProvider('provideScenarioThroughTheMockServerCases')]
    public function testScenarioThroughTheMockServer(string $id, ?string $case, string $http): void
    {
        if ($id === '') {
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }
        $result = Runner::run($id, $case, true, self::$server, $http);

        if (\str_starts_with($id, 'controls/')) {
            self::assertSame('failed', $result['status'], "{$id} is a negative control and must fail");

            return;
        }

        if ($result['status'] === 'not-applicable') {
            $expected = self::notApplicableReason($http, $id, $case);
            self::assertNotNull($expected, "{$id} is not-applicable for no manifest requires condition: ".($result['reason'] ?? ''));
            self::assertSame($expected, $result['reason'] ?? null);

            return;
        }

        $notApplicable = $result['notApplicable'] ?? null;
        $expectedReason = self::notApplicableReason($http, $id, $case);
        if ($expectedReason !== null) {
            self::assertIsArray($notApplicable, "{$id}: the socket pass must say why it was left out");
            self::assertArrayHasKey('socket', $notApplicable, "{$id}: the socket pass must say why it was left out");
            self::assertSame(
                $expectedReason,
                $notApplicable['socket'],
                "{$id}: the socket pass is left out for a reason no manifest requires condition gives",
            );
        } else {
            self::assertArrayNotHasKey('socket', \is_array($notApplicable) ? $notApplicable : []);
        }

        self::assertSame('passed', $result['status'], $result['reason'] ?? '');
    }

    /**
     * @return iterable<string, array{string, null|string, string}>
     */
    public static function provideScenarioThroughTheMockServerCases(): iterable
    {
        if (!Support::present()) {
            if (Support::inCi()) {
                throw new \RuntimeException('The conformance submodule is empty; run git submodule update --init');
            }

            yield 'the conformance submodule is not checked out' => ['', null, ''];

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

    /**
     * The reason a stack may leave a scenario out: its known runner policy, or a manifest `requires` condition it
     * doesn't meet, or null when neither applies and a not-applicable result is invalid.
     */
    private static function notApplicableReason(string $http, string $id, ?string $case): ?string
    {
        $scenario = Support::scenario($id, $case);
        $inapplicable = HttpClients::inapplicable($http, $scenario);
        if ($inapplicable !== null) {
            return "{$http}: {$inapplicable}";
        }
        foreach (Support::manifestRequires($id, $case) as $requires) {
            if (!HttpClients::meets($http, $requires, $scenario)) {
                return "{$http}: {$requires}";
            }
        }

        return null;
    }
}
