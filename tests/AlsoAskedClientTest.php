<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Client;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Defaults;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface as PsrClient;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;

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

        $stack = HandlerStack::create(new MockHandler([new Response(503, ['Content-Type' => 'application/json'], '{"status":"internal_server"}')]));
        $stack->unshift(static fn (callable $next): callable => static function (RequestInterface $request, array $given) use ($next, $sent) {
            $sent->append($request);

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
        $config = ClientFactory::config($client);
        self::assertSame(Environment::Sandbox, $client->environment());
        self::assertSame(Environment::Sandbox, $config->environment);
        self::assertSame('http://127.0.0.1:9/custom/v1.1', $config->baseUrl);
        self::assertSame(7.0, $config->requestTimeout);
        self::assertSame(0, $config->maxRetries);
        self::assertSame(3.0, $config->maxRetryWait);
        self::assertStringContainsString('my-app/1.0', $config->userAgent);
        self::assertSame('http://127.0.0.1:9/custom/v1.1/account', (string) $request->getUri());
        self::assertStringContainsString('my-app/1.0', $request->getHeaderLine('User-Agent'));
    }

    public function testTheMaxRetryWaitIsTheLongestRetryAfterThatIsSlept(): void
    {
        $sent = 0;
        $stack = HandlerStack::create(new MockHandler([new Response(429, ['Retry-After' => '5', 'Content-Type' => 'application/json'], '{"status":"rate_limit_exceeded"}')]));
        $stack->unshift(static function (callable $next) use (&$sent): callable {
            return static function (RequestInterface $request, array $options) use ($next, &$sent) {
                ++$sent;

                return $next($request, $options);
            };
        });
        $client = new AlsoAskedClient(self::SANDBOX_KEY, maxRetries: 1, maxRetryWait: 3, httpClient: new \GuzzleHttp\Client(['handler' => $stack]));

        try {
            $client->getAccount();
            self::fail('A Retry-After above maxRetryWait is not slept');
        } catch (RateLimitException $error) {
            self::assertSame(1, $error->attempts);
            self::assertSame(5.0, $error->retryAfter);
            self::assertTrue($error->retryable);
        }
        self::assertSame(1, $sent);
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
        /** @var \ArrayObject<int, RequestInterface> $sent */
        $sent = new \ArrayObject();
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], '{"id":"a-1"}')]));
        $stack->unshift(static function (callable $next) use ($sent): callable {
            return static function (RequestInterface $request, array $options) use ($next, $sent) {
                $sent->append($request);

                return $next($request, $options);
            };
        });
        \putenv('ALSOASKED_API_KEY='.self::SANDBOX_KEY);
        \putenv('ALSOASKED_BASE_URL=http://127.0.0.1:9/v1.1/');

        try {
            $client = AlsoAskedClient::fromEnv(httpClient: new \GuzzleHttp\Client(['handler' => $stack]));
            self::assertSame(Environment::Sandbox, $client->environment());
            $client->getAccount();
            $request = $sent->getArrayCopy()[0] ?? self::fail('No request was sent');
            self::assertSame('http://127.0.0.1:9/v1.1/account', (string) $request->getUri());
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

    public function testTheLoggerReceivesAttemptResponseAndRetryDiagnosticsWithoutTheKey(): void
    {
        $messages = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(503, ['Content-Type' => 'application/json'], '{"status":"internal_server"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"id":"a-1"}'),
        ]));
        $client = new AlsoAskedClient(
            self::SANDBOX_KEY,
            maxRetries: 1,
            httpClient: new \GuzzleHttp\Client(['handler' => $stack]),
            logger: static function (string $message) use (&$messages): void {
                $messages[] = $message;
            },
        );

        $client->getAccount();

        self::assertNotSame([], $messages);
        self::assertTrue(self::anyContains($messages, 'GET /account'));
        self::assertTrue(self::anyContains($messages, '503'));
        self::assertTrue(self::anyContains($messages, '200'));
        self::assertTrue(self::anyContains($messages, 'Retrying'));
        foreach ($messages as $message) {
            self::assertStringNotContainsString(self::SANDBOX_KEY, $message);
        }
    }

    public function testFromEnvAcceptsALogger(): void
    {
        $messages = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], '{"id":"a-1"}')]));
        \putenv('ALSOASKED_API_KEY='.self::SANDBOX_KEY);
        \putenv('ALSOASKED_BASE_URL=http://127.0.0.1:9/v1.1');

        try {
            $client = AlsoAskedClient::fromEnv(
                httpClient: new \GuzzleHttp\Client(['handler' => $stack]),
                logger: static function (string $message) use (&$messages): void {
                    $messages[] = $message;
                },
            );
            $client->getAccount();
        } finally {
            \putenv('ALSOASKED_API_KEY');
            \putenv('ALSOASKED_BASE_URL');
        }

        self::assertTrue(self::anyContains($messages, 'GET /account'));
    }

    public function testAPsr3LoggerReceivesDebugDiagnostics(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string}> */
            public array $records = [];

            /**
             * @param mixed $level
             * @param array<array-key, mixed> $context
             */
            #[\Override]
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message];
            }
        };
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], '{"id":"a-1"}')]));
        $client = new AlsoAskedClient(
            self::SANDBOX_KEY,
            maxRetries: 0,
            httpClient: new \GuzzleHttp\Client(['handler' => $stack]),
            logger: $logger,
        );

        $client->getAccount();

        self::assertNotSame([], $logger->records);
        foreach ($logger->records as $record) {
            self::assertSame('debug', $record['level']);
            self::assertStringNotContainsString(self::SANDBOX_KEY, $record['message']);
        }
    }

    public function testAThrowingLoggerDoesNotLoseACreatedSearch(): void
    {
        foreach ([
            static function (string $message): void {
                throw new \RuntimeException('The callable logger throws.');
            },
            new class extends AbstractLogger {
                /**
                 * @param mixed $level
                 * @param array<array-key, mixed> $context
                 */
                #[\Override]
                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    throw new \RuntimeException('The PSR-3 logger throws.');
                }
            },
        ] as $logger) {
            $stack = HandlerStack::create(new MockHandler([
                new Response(200, ['Content-Type' => 'application/json'], '{"id":"a-1","status":"success","queries":[]}'),
            ]));
            $client = new AlsoAskedClient(
                self::SANDBOX_KEY,
                maxRetries: 0,
                httpClient: new \GuzzleHttp\Client(['handler' => $stack]),
                logger: $logger,
            );

            $search = $client->performSearch('one');

            self::assertSame('a-1', $search->id);
            self::assertNotNull($search->meta?->idempotencyKey);
        }
    }

    public function testAPsr18ClientSendsTheFirstSearchPostAsynchronous(): void
    {
        $psr = new class implements PsrClient {
            public ?string $body = null;

            #[\Override]
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->body = (string) $request->getBody();

                return new Response(200, ['Content-Type' => 'application/json'], '{"id":"a-1","status":"success","queries":[]}');
            }
        };
        $client = new AlsoAskedClient(self::SANDBOX_KEY, maxRetries: 0, httpClient: $psr);

        $search = $client->performSearch('one');

        self::assertSame('a-1', $search->id);
        $body = $psr->body;
        self::assertIsString($body);
        $decoded = \json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['async'] ?? null);
    }

    public function testPerCallOptionsAreValidatedBeforeAnythingIsSent(): void
    {
        $sent = 0;
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->unshift(static function (callable $next) use (&$sent): callable {
            return static function (RequestInterface $request, array $options) use ($next, &$sent) {
                ++$sent;

                return $next($request, $options);
            };
        });
        $client = new AlsoAskedClient(self::SANDBOX_KEY, httpClient: new \GuzzleHttp\Client(['handler' => $stack]));
        $cases = [
            'getAccount' => [static fn (): mixed => $client->getAccount(requestTimeout: 0), 'requestTimeout'],
            'listSearches' => [static fn (): mixed => $client->listSearches(maxRetryWait: NAN), 'maxRetryWait'],
            'getSearch' => [static fn (): mixed => $client->getSearch('a-1', maxRetries: -1), 'maxRetries'],
            'deleteSearch' => [static fn (): mixed => $client->deleteSearch('a-1', maxRetryWait: -0.5), 'maxRetryWait'],
            'performSearch' => [static fn (): mixed => $client->performSearch('a', requestTimeout: INF), 'requestTimeout'],
            'startSearch' => [static fn (): mixed => $client->startSearch('a', maxRetries: -1), 'maxRetries'],
            'waitForSearch' => [static fn (): mixed => $client->waitForSearch('a-1', requestTimeout: -1), 'requestTimeout'],
            'iterateSearches' => [static fn (): mixed => \iterator_to_array($client->iterateSearches(maxRetryWait: INF), false), 'maxRetryWait'],
        ];

        foreach ($cases as $name => [$call, $argument]) {
            try {
                $call();
                self::fail("{$name} must refuse the invalid per-call option");
            } catch (InvalidArgumentException $error) {
                self::assertSame($argument, $error->argument, $name);
            }
        }
        self::assertSame(0, $sent);
    }

    public function testPerCallRetryOptionsOverrideTheClients(): void
    {
        /** @var \ArrayObject<int, RequestInterface> $sent */
        $sent = new \ArrayObject();
        $stack = HandlerStack::create(new MockHandler([
            new Response(503, ['Content-Type' => 'application/json'], '{"status":"internal_server"}'),
            new Response(503, ['Content-Type' => 'application/json'], '{"status":"internal_server"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"id":"a-1"}'),
        ]));
        $stack->unshift(static function (callable $next) use ($sent): callable {
            return static function (RequestInterface $request, array $options) use ($next, $sent) {
                $sent->append($request);

                return $next($request, $options);
            };
        });
        $client = new AlsoAskedClient(self::SANDBOX_KEY, maxRetries: 0, httpClient: new \GuzzleHttp\Client(['handler' => $stack]));

        try {
            $client->getAccount(maxRetries: 0);
            self::fail('No retries were requested');
        } catch (AlsoAskedException) {
        }
        self::assertCount(1, $sent);

        $client->getAccount(maxRetries: 1);
        self::assertCount(3, $sent);
    }

    public function testPerCallMaxRetryWaitOverridesTheClients(): void
    {
        $sent = 0;
        $stack = HandlerStack::create(new MockHandler([
            new Response(429, ['Retry-After' => '5', 'Content-Type' => 'application/json'], '{"status":"rate_limit_exceeded"}'),
        ]));
        $stack->unshift(static function (callable $next) use (&$sent): callable {
            return static function (RequestInterface $request, array $options) use ($next, &$sent) {
                ++$sent;

                return $next($request, $options);
            };
        });
        $client = new AlsoAskedClient(self::SANDBOX_KEY, maxRetries: 1, maxRetryWait: 60, httpClient: new \GuzzleHttp\Client(['handler' => $stack]));

        try {
            $client->getAccount(maxRetryWait: 0);
            self::fail('A Retry-After above the per-call maxRetryWait is not slept');
        } catch (RateLimitException $error) {
            self::assertSame(1, $error->attempts);
        }
        self::assertSame(1, $sent);
    }

    /**
     * @param list<string> $messages
     */
    private static function anyContains(array $messages, string $needle): bool
    {
        foreach ($messages as $message) {
            if (\str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }
}
