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
    /**
     * The scenarios Symfony's curl client can't pass: it resends a GET itself, up to twice, when the connection resets
     * before the response (symfony/http-client's CurlResponse::perform), so the server sees more requests than the SDK
     * sent attempts.
     */
    private const SYMFONY_CURL_RESENDS_GET = [
        'edge/reset-on-get-search',
        'faults/reset-before-write',
        'lifecycle/poll-faults-after-success',
        'requests/secrets-redaction#injected',
        'requests/secrets-redaction#readme-form',
        'requests/secrets-redaction#sdk',
        'wire/reset-after-write',
        'wire/reset-before-write',
    ];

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
                if ($http === 'symfony-curl' && \in_array($key, self::SYMFONY_CURL_RESENDS_GET, true)) {
                    continue;
                }

                yield "{$http} {$key}" => [$item['id'], $item['case'], $http];
            }
        }
    }
}
