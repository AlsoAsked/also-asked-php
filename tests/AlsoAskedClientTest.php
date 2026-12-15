<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Client;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Defaults;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 */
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

    public function testThePublicConstructorPassesEachOptionToItsPlace(): void
    {
        /** @var \ArrayObject<int, RequestInterface> $sent */
        $sent = new \ArrayObject();

        /** @var \ArrayObject<string, mixed> $options */
        $options = new \ArrayObject();
        $stack = HandlerStack::create(new MockHandler([new Response(503, ['Content-Type' => 'application/json'], '{"status":"internal_server"}')]));
        $stack->unshift(static fn (callable $next): callable => static function (RequestInterface $request, array $given) use ($next, $sent, $options) {
            $sent->append($request);
            $options->exchangeArray($given);

            return $next($request, $given);
        });
        $client = new AlsoAskedClient(
            self::SANDBOX_KEY,
            Environment::Sandbox,
            'http://127.0.0.1:9/custom/v1.1',
            7,
            0,
            3,
            new \GuzzleHttp\Client(['handler' => $stack]),
            'my-app/1.0',
        );

        try {
            $client->getAccount();
            self::fail('A 503 with no retries is an error');
        } catch (AlsoAskedException) {
        }

        self::assertCount(1, $sent);
        $request = $sent->getArrayCopy()[0] ?? self::fail('No request was sent');
        self::assertSame('http://127.0.0.1:9/custom/v1.1/account', (string) $request->getUri());
        self::assertStringContainsString('my-app/1.0', $request->getHeaderLine('User-Agent'));
        self::assertEqualsWithDelta(7.0, $options->getArrayCopy()['connect_timeout'] ?? null, 0.0001);
    }

    public function testTheMaxRetryWaitIsTheLongestRetryAfterThatIsSlept(): void
    {
        $stack = HandlerStack::create(new MockHandler([new Response(429, ['Retry-After' => '5', 'Content-Type' => 'application/json'], '{"status":"rate_limit_exceeded"}')]));
        $client = new AlsoAskedClient(self::SANDBOX_KEY, maxRetries: 1, maxRetryWait: 3, httpClient: new \GuzzleHttp\Client(['handler' => $stack]));

        $this->expectException(RateLimitException::class);
        $client->getAccount();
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

        self::assertStringNotContainsString('conformance0000', \serialize($client));
        self::assertStringNotContainsString('conformance0000', \print_r($client, true));
        $this->expectException(\LogicException::class);
        \unserialize(\serialize($client));
    }

    public function testANewIdempotencyKeyIsAVersion4Uuid(): void
    {
        $client = new AlsoAskedClient(self::SANDBOX_KEY, httpClient: new \GuzzleHttp\Client());

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $client->newIdempotencyKey());
        self::assertNotSame($client->newIdempotencyKey(), $client->newIdempotencyKey());
    }

    public function testEachOptionIsCheckedBeforeAnyRequest(): void
    {
        $http = new \GuzzleHttp\Client();
        $cases = [
            'requestTimeout' => static fn (): AlsoAskedClient => new AlsoAskedClient(self::SANDBOX_KEY, requestTimeout: -1, httpClient: $http),
            'a zero requestTimeout' => static fn (): AlsoAskedClient => new AlsoAskedClient(self::SANDBOX_KEY, requestTimeout: 0, httpClient: $http),
            'maxRetries' => static fn (): AlsoAskedClient => new AlsoAskedClient(self::SANDBOX_KEY, maxRetries: -1, httpClient: $http),
            'maxRetryWait' => static fn (): AlsoAskedClient => new AlsoAskedClient(self::SANDBOX_KEY, maxRetryWait: NAN, httpClient: $http),
            'userAgentSuffix' => static fn (): AlsoAskedClient => new AlsoAskedClient(self::SANDBOX_KEY, userAgentSuffix: "a\nb", httpClient: $http),
            'a base URL that doesn\'t parse' => static fn (): AlsoAskedClient => new AlsoAskedClient(self::SANDBOX_KEY, baseUrl: 'http://', httpClient: $http),
            'a base URL that is neither https nor loopback' => static fn (): AlsoAskedClient => new AlsoAskedClient(self::SANDBOX_KEY, baseUrl: 'ftp://example.com/v1.1', httpClient: $http),
        ];

        foreach ($cases as $name => $build) {
            $refused = false;

            try {
                $build();
            } catch (ConfigurationException) {
                $refused = true;
            }
            self::assertTrue($refused, "{$name} must be refused");
        }
    }

    public function testFromEnvReadsTheKeyAndTheBaseUrl(): void
    {
        \putenv('ALSOASKED_API_KEY='.self::SANDBOX_KEY);
        \putenv('ALSOASKED_BASE_URL=http://127.0.0.1:9/v1.1/');

        try {
            $client = AlsoAskedClient::fromEnv(httpClient: new \GuzzleHttp\Client());
            self::assertSame(['environment' => 'sandbox', 'baseUrl' => 'http://127.0.0.1:9/v1.1'], $client->__debugInfo());
            self::assertSame(Environment::Sandbox, $client->environment());
        } finally {
            \putenv('ALSOASKED_API_KEY');
            \putenv('ALSOASKED_BASE_URL');
        }
    }

    public function testFromEnvWithoutAKeyIsAConfigurationError(): void
    {
        \putenv('ALSOASKED_API_KEY');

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
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/UPGRADE\.md/');
        Client::create('aa-live-whatever');
    }

    public function testAClosedClientRefusesEveryCallBeforeCheckingArguments(): void
    {
        $stack = HandlerStack::create(new MockHandler([]));
        $client = new AlsoAskedClient(self::SANDBOX_KEY, httpClient: new \GuzzleHttp\Client(['handler' => $stack]));
        $client->close();
        $calls = [
            'getAccount' => static fn (): mixed => $client->getAccount(),
            'listSearches' => static fn (): mixed => $client->listSearches(),
            'getSearch' => static fn (): mixed => $client->getSearch('bad!'),
            'deleteSearch' => static fn (): mixed => $client->deleteSearch('bad!'),
            'performSearch' => static fn (): mixed => $client->performSearch([]),
            'startSearch' => static fn (): mixed => $client->startSearch([]),
            'waitForSearch' => static fn (): mixed => $client->waitForSearch('bad!'),
            'iterateSearches' => static fn (): mixed => \iterator_to_array($client->iterateSearches(), false),
            'newIdempotencyKey' => static fn (): mixed => $client->newIdempotencyKey(),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call();
                self::fail("{$name} must refuse a closed client");
            } catch (ConfigurationException $error) {
                self::assertStringContainsString('closed', $error->getMessage());
            }
        }
    }
}
