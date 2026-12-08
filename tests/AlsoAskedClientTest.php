<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Client;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Defaults;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AlsoAskedClient::class)]
#[CoversClass(Client::class)]
#[CoversClass(Config::class)]
#[CoversClass(Defaults::class)]
final class AlsoAskedClientTest extends TestCase
{
    private const SANDBOX_KEY = 'aa-sandbox-conformance0000000000000000000000000000';

    public function testTheKeyPrefixPicksTheEnvironment(): void
    {
        self::assertSame(Environment::Sandbox, (new AlsoAskedClient(self::SANDBOX_KEY, httpClient: new \GuzzleHttp\Client()))->environment());
        self::assertSame(Environment::Live, (new AlsoAskedClient('aa-live-conformance0000000000000000000000000000', httpClient: new \GuzzleHttp\Client()))->environment());
    }

    public function testAKeyFromTheOtherEnvironmentFailsLocallyWithoutShowingTheKey(): void
    {
        try {
            new AlsoAskedClient('aa-live-conformance0000000000000000000000000000', Environment::Sandbox);
            self::fail('A live key is not a sandbox key');
        } catch (ConfigurationException $error) {
            self::assertStringNotContainsString('conformance0000', $error->getMessage());
        }
    }

    public function testTheClientNeverSerialisesOrDumpsItsKey(): void
    {
        $client = new AlsoAskedClient(self::SANDBOX_KEY, httpClient: new \GuzzleHttp\Client());

        self::assertStringNotContainsString('conformance0000', serialize($client));
        self::assertStringNotContainsString('conformance0000', print_r($client, true));
        $this->expectException(\LogicException::class);
        unserialize(serialize($client));
    }

    public function testANewIdempotencyKeyIsAVersion4Uuid(): void
    {
        $client = new AlsoAskedClient(self::SANDBOX_KEY, httpClient: new \GuzzleHttp\Client());

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $client->newIdempotencyKey());
        self::assertNotSame($client->newIdempotencyKey(), $client->newIdempotencyKey());
    }

    public function testFromEnvReadsTheKeyAndTheBaseUrl(): void
    {
        putenv('ALSOASKED_API_KEY='.self::SANDBOX_KEY);
        putenv('ALSOASKED_BASE_URL=http://127.0.0.1:9/v1.1/');

        try {
            $client = AlsoAskedClient::fromEnv(httpClient: new \GuzzleHttp\Client());
            self::assertSame('http://127.0.0.1:9/v1.1', $client->baseUrl());
            self::assertSame(Environment::Sandbox, $client->environment());
        } finally {
            putenv('ALSOASKED_API_KEY');
            putenv('ALSOASKED_BASE_URL');
        }
    }

    public function testFromEnvWithoutAKeyIsAConfigurationError(): void
    {
        putenv('ALSOASKED_API_KEY');

        $this->expectException(ConfigurationException::class);
        AlsoAskedClient::fromEnv(httpClient: new \GuzzleHttp\Client());
    }

    public function testThePlainHttpBaseUrlIsRefusedOutsideLoopback(): void
    {
        $this->expectException(ConfigurationException::class);
        new AlsoAskedClient(self::SANDBOX_KEY, baseUrl: 'http://example.com/v1.1', httpClient: new \GuzzleHttp\Client());
    }

    public function testABaseUrlWithoutAVersionPathIsRefused(): void
    {
        try {
            new AlsoAskedClient(self::SANDBOX_KEY, baseUrl: 'https://alsoaskedapi.com', httpClient: new \GuzzleHttp\Client());
            self::fail('The base URL has no path');
        } catch (ConfigurationException $error) {
            self::assertStringContainsString('/v1.1', $error->getMessage());
        }
    }

    public function testTheVersion1ClientPointsToTheUpgradeGuide(): void
    {
        try {
            Client::create('aa-live-whatever');
            self::fail('The version 1 client no longer exists');
        } catch (\LogicException $error) {
            self::assertStringContainsString('UPGRADE.md', $error->getMessage());
        }
    }
}
