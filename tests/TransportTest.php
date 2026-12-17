<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\BodyReader;
use AlsoAsked\Api\Internal\Http\BodyReadFailure;
use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Http\Transport\GuzzleTransport;
use AlsoAsked\Api\Internal\Http\Transport\PsrBody;
use AlsoAsked\Api\Internal\Http\Transport\PsrTransport;
use AlsoAsked\Api\Internal\Http\Transport\RequestBuildFailure;
use AlsoAsked\Api\Internal\Http\Transport\SymfonyBody;
use AlsoAsked\Api\Internal\Http\Transport\SymfonyTransport;
use AlsoAsked\Api\Internal\Http\Transport\TransportFactory;
use AlsoAsked\Api\Internal\Http\Transport\TransportFailure;
use AlsoAsked\Api\Internal\Http\Transport\Wire;
use AlsoAsked\Api\Internal\Retry\Requester;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Internal\Time\Deadline;
use AlsoAsked\Api\Internal\Tuning;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpClient\Exception\TimeoutException as SymfonyTimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException as SymfonyTransportException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface as SymfonyResponse;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * @internal
 */
#[CoversClass(PsrTransport::class)]
#[CoversClass(PsrBody::class)]
#[CoversClass(SymfonyBody::class)]
#[CoversClass(SymfonyTransport::class)]
#[CoversClass(GuzzleTransport::class)]
#[CoversClass(TransportFactory::class)]
#[CoversClass(Requester::class)]
#[CoversClass(RequestBuildFailure::class)]
final class TransportTest extends TestCase
{
    public function testAnObjectThatIsNoHttpClientIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);
        TransportFactory::create(new \stdClass());
    }

    public function testAPsrClientGetsAPsrTransport(): void
    {
        $client = new class implements ClientInterface {
            #[\Override]
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new \LogicException('Nothing is sent.');
            }
        };

        $transport = TransportFactory::create($client);
        self::assertInstanceOf(PsrTransport::class, $transport);
        self::assertFalse($transport->hasKnownTimeout());
    }

    public function testASymfonyClientGetsASymfonyTransportAndNoClientGetsGuzzle(): void
    {
        /** @var \ArrayObject<int, array{method: string, url: string, options: array<array-key, mixed>}> $seen */
        $seen = new \ArrayObject();
        $symfony = TransportFactory::create($this->symfonyClient($seen));
        self::assertInstanceOf(SymfonyTransport::class, $symfony);
        self::assertTrue($symfony->hasKnownTimeout());
        $guzzle = TransportFactory::create(null);
        self::assertInstanceOf(GuzzleTransport::class, $guzzle);
        self::assertTrue($guzzle->hasKnownTimeout());
    }

    public function testAFailureOfAPsrClientIsATransportFailure(): void
    {
        $client = new class implements ClientInterface {
            #[\Override]
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new \RuntimeException('connection refused');
            }
        };
        $transport = new PsrTransport($client, new HttpFactory(), new HttpFactory());
        $request = new Request('POST', 'http://127.0.0.1/v1.1/search', ['X-Test' => '1'], '{}', 5.0, 5.0);

        try {
            $transport->send($request);
            self::fail('A client that throws gives no response');
        } catch (TransportFailure $failure) {
            self::assertStringContainsString('connection refused', $failure->getMessage());
            self::assertFalse($failure->timedOut);
        }
    }

    public function testAPsr17FactoryFailureIsNotRetriedOrMarkedAsAnUnknownOutcome(): void
    {
        $http = new class implements ClientInterface {
            private int $calls = 0;

            #[\Override]
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                ++$this->calls;

                throw new \LogicException('The request is never sent.');
            }

            public function calls(): int
            {
                return $this->calls;
            }
        };
        $requests = new class implements RequestFactoryInterface {
            private int $calls = 0;

            #[\Override]
            public function createRequest(string $method, mixed $uri): RequestInterface
            {
                ++$this->calls;

                throw new \RuntimeException('bad request');
            }

            public function calls(): int
            {
                return $this->calls;
            }
        };
        $transport = new PsrTransport($http, $requests, new HttpFactory());
        $config = new Config(
            'aa-sandbox-conformance0000000000000000000000000000',
            Environment::Sandbox,
            'http://127.0.0.1/v1.1',
            new Tuning(null, 2, 60, null),
        );
        $client = ClientFactory::create(
            $config,
            $transport,
            new Seams(new VirtualClock(1_796_126_400.0), static fn (): float => 0.0),
        );

        try {
            $client->startSearch('one');
            self::fail('A factory that throws gives no request');
        } catch (ConfigurationException $failure) {
            self::assertStringContainsString('bad request', $failure->getMessage());
        }
        self::assertSame(1, $requests->calls());
        self::assertSame(0, $http->calls());
    }

    public function testASymfonyBodySkipsEmptyChunksAndEndsAtTheLastOne(): void
    {
        $body = $this->symfonyBody(static fn (SymfonyResponse $response): \Generator => self::chunks($response, self::chunk(''), self::chunk('ab'), self::chunk('', last: true)));

        self::assertSame('ab', $body->read());
        self::assertNull($body->read());
    }

    public function testASymfonyBodyReturnsTheLastChunksContentAndThenEnds(): void
    {
        $body = $this->symfonyBody(static fn (SymfonyResponse $response): \Generator => self::chunks($response, self::chunk('ab'), self::chunk('cd', last: true)));

        self::assertSame('ab', $body->read());
        self::assertSame('cd', $body->read());
        self::assertNull($body->read());
    }

    public function testASymfonyBodyTimeoutChunkIsATimedOutFailure(): void
    {
        $body = $this->symfonyBody(static fn (SymfonyResponse $response): \Generator => self::chunks($response, self::chunk('', timeout: true)));

        try {
            $body->read();
            self::fail('A timeout chunk fails the read');
        } catch (BodyFailure $failure) {
            self::assertTrue($failure->timedOut);
            self::assertStringContainsString('No body bytes arrived for 5 seconds', $failure->getMessage());
        }
    }

    public function testASymfonyBodyTransportExceptionIsMappedAndClassified(): void
    {
        foreach ([
            [new SymfonyTimeoutException('Operation timed out'), true],
            [new class('connection reset') extends \RuntimeException implements TransportExceptionInterface {}, false],
        ] as [$failure, $timedOut]) {
            $message = $failure->getMessage();
            $body = $this->symfonyBody(static fn (SymfonyResponse $response): \Generator => self::chunks($response, self::chunk('', failure: $failure)));

            try {
                $body->read();
                self::fail('A broken chunk fails the read');
            } catch (BodyFailure $caught) {
                self::assertSame($timedOut, $caught->timedOut);
                self::assertStringContainsString("The response body broke: {$message}", $caught->getMessage());
                self::assertSame($failure, $caught->getPrevious());
            }
        }
    }

    public function testASymfonyBodyFailureAfterTheAttemptDeadlineIsATimeout(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $failure = new class('connection reset') extends \RuntimeException implements TransportExceptionInterface {};
        $body = $this->symfonyBody(static function (SymfonyResponse $response) use ($clock, $failure): \Generator {
            $clock->sleep(6.0);

            yield $response => self::chunk('', failure: $failure);
        });
        $reader = new BodyReader($clock, 30.0, $clock);

        try {
            $reader->read(new Reply(200, [], $body), CallBounds::of(), new Deadline($clock, 6.0));
            self::fail('A broken body fails the read');
        } catch (BodyReadFailure $caught) {
            self::assertTrue($caught->timedOut);
            self::assertStringContainsString(
                'The attempt timed out while reading the body',
                $caught->getPrevious()?->getMessage() ?? '',
            );
        }
    }

    public function testASymfonyTransportPassesTheSdkOptionsToTheClient(): void
    {
        /** @var \ArrayObject<int, array{method: string, url: string, options: array<array-key, mixed>}> $seen */
        $seen = new \ArrayObject();
        $transport = new SymfonyTransport($this->symfonyClient($seen));

        $reply = $transport->send(new Request('POST', 'http://127.0.0.1/v1.1/search', ['X-Api-Key' => 'key'], '{}', 5.0, 6.0));
        $first = $seen->getArrayCopy()[0] ?? self::fail('The request was not sent');
        $options = $first['options'];
        self::assertSame('POST', $first['method']);
        self::assertSame('http://127.0.0.1/v1.1/search', $first['url']);
        self::assertSame(['X-Api-Key' => 'key'], $options['headers'] ?? null);
        self::assertSame(0, $options['max_redirects'] ?? null);
        self::assertSame(5.0, $options['timeout'] ?? null);
        self::assertSame(5.0, $options['max_duration'] ?? null);
        self::assertFalse($options['buffer'] ?? null);
        self::assertSame('{}', $options['body'] ?? null);
        self::assertSame(200, $reply->status);

        $transport->send(new Request('GET', 'http://127.0.0.1/v1.1/account', [], null, 3.5, 30.0));
        $second = $seen->getArrayCopy()[1] ?? self::fail('The second request was not sent');
        self::assertSame(3.5, $second['options']['timeout'] ?? null);
        self::assertSame(3.5, $second['options']['max_duration'] ?? null);
        self::assertArrayNotHasKey('body', $second['options']);
    }

    public function testASymfonyTransportFailureIsATransportFailure(): void
    {
        $client = new class implements HttpClientInterface {
            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function request(string $method, string $url, array $options = []): SymfonyResponse
            {
                throw new \RuntimeException('connection refused');
            }

            #[\Override]
            public function stream(iterable|SymfonyResponse $responses, ?float $timeout = null): ResponseStreamInterface
            {
                throw new \LogicException('No stream is read.');
            }

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function withOptions(array $options): static
            {
                return $this;
            }
        };
        $transport = new SymfonyTransport($client);

        try {
            $transport->send(new Request('GET', 'http://127.0.0.1/v1.1/account', [], null, 5.0, 30.0));
            self::fail('A client that throws gives no response');
        } catch (TransportFailure $failure) {
            self::assertStringContainsString('connection refused', $failure->getMessage());
            self::assertFalse($failure->timedOut);
        }
    }

    public function testASymfonyTransportHeaderTimeoutUsesItsNativeTimeoutChunk(): void
    {
        $timeout = self::chunk('', timeout: true);
        $client = new class($timeout) implements HttpClientInterface {
            public function __construct(private readonly ChunkInterface $timeout) {}

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function request(string $method, string $url, array $options = []): SymfonyResponse
            {
                return new MockResponse('');
            }

            #[\Override]
            public function stream(iterable|SymfonyResponse $responses, ?float $timeout = null): ResponseStreamInterface
            {
                $response = $responses instanceof SymfonyResponse ? $responses : throw new \LogicException('One response expected.');

                return new ResponseStream((function () use ($response): \Generator {
                    yield $response => $this->timeout;
                })());
            }

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function withOptions(array $options): static
            {
                return $this;
            }
        };
        $transport = new SymfonyTransport($client);

        try {
            $transport->send(new Request('GET', 'http://127.0.0.1/v1.1/account', [], null, 5.0, 30.0));
            self::fail('A timeout chunk gives no response');
        } catch (TransportFailure $failure) {
            self::assertTrue($failure->timedOut);
            self::assertStringContainsString('timed out waiting for the response headers', $failure->getMessage());
        }
    }

    public function testGuzzle7ArmsTheBodyInactivityLimitOnlyAfterTheHeaders(): void
    {
        if (!\defined('CURLOPT_PROGRESSFUNCTION') || !\defined('CURLOPT_LOW_SPEED_LIMIT') || !\defined('CURLOPT_LOW_SPEED_TIME')) {
            self::markTestSkipped('ext-curl is needed for the Guzzle 7 curl options');
        }
        $clock = new VirtualClock(1_000.0);
        $client = new class($clock) implements GuzzleClientInterface {
            /** @var array<array-key, mixed> */
            public array $options = [];

            /** @var list<int> */
            public array $beforeHeaders = [];

            public int $atLimit = -1;

            public int $belowLimit = -1;

            public function __construct(private readonly VirtualClock $clock) {}

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function send(RequestInterface $request, array $options = []): ResponseInterface
            {
                $this->options = $options;
                $curl = $options['curl'] ?? null;
                if (!\is_array($curl)) {
                    throw new \LogicException('The Guzzle 7 transport sets curl options.');
                }
                $progress = $curl[\constant('CURLOPT_PROGRESSFUNCTION')] ?? null;
                if (!\is_callable($progress)) {
                    throw new \LogicException('The curl progress callback is set.');
                }
                $before = $progress(null, 0, 0, 0, 0);
                $this->beforeHeaders[] = \is_int($before) ? $before : throw new \LogicException('The progress callback returns an int.');
                $this->clock->sleep(0.8);
                $before = $progress(null, 0, 0, 0, 0);
                $this->beforeHeaders[] = \is_int($before) ? $before : throw new \LogicException('The progress callback returns an int.');
                $onHeaders = $options['on_headers'] ?? null;
                if (!\is_callable($onHeaders)) {
                    throw new \LogicException('The headers callback is set.');
                }
                $onHeaders(new Response(200, [], 'ok'), $request);
                $this->clock->sleep(0.2);
                $below = $progress(null, 0, 0, 0, 0);
                $this->belowLimit = \is_int($below) ? $below : throw new \LogicException('The progress callback returns an int.');
                $this->clock->sleep(0.05);
                $at = $progress(null, 0, 0, 0, 0);
                $this->atLimit = \is_int($at) ? $at : throw new \LogicException('The progress callback returns an int.');

                return new Response(200, [], 'ok');
            }

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function sendAsync(RequestInterface $request, array $options = []): PromiseInterface
            {
                throw new \LogicException('No async request.');
            }

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function request(string $method, mixed $uri, array $options = []): ResponseInterface
            {
                throw new \LogicException('No convenience request.');
            }

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function requestAsync(string $method, mixed $uri, array $options = []): PromiseInterface
            {
                throw new \LogicException('No async convenience request.');
            }

            /**
             * Guzzle 7's ClientInterface still declares getConfig(); Guzzle 8 removed it from the interface.
             */
            public function getConfig(?string $option = null): mixed
            {
                return $option === null ? [] : null;
            }
        };
        $transport = new GuzzleTransport($client, 7, $clock);

        $reply = $transport->send(new Request('GET', 'http://127.0.0.1/v1.1/account', [], null, 5.0, 0.25));

        self::assertSame(200, $reply->status);
        self::assertSame([0, 0], $client->beforeHeaders);
        self::assertSame(0, $client->belowLimit);
        self::assertSame(1, $client->atLimit);
        self::assertArrayNotHasKey('progress', $client->options);
        $curl = $client->options['curl'] ?? [];
        self::assertIsArray($curl);
        self::assertArrayNotHasKey((int) \constant('CURLOPT_LOW_SPEED_LIMIT'), $curl);
        self::assertArrayNotHasKey((int) \constant('CURLOPT_LOW_SPEED_TIME'), $curl);
        self::assertSame(5.0, $client->options['timeout'] ?? null);
        self::assertSame(5.0, $client->options['connect_timeout'] ?? null);
        self::assertSame(5.0, $client->options['read_timeout'] ?? null);
    }

    public function testReadTimeoutIsTheRequestTimeoutForGuzzle7And8(): void
    {
        foreach ([7, 8] as $major) {
            $seen = new \ArrayObject();
            $client = new class($seen) implements GuzzleClientInterface {
                /**
                 * @param \ArrayObject<int, array<array-key, mixed>> $seen
                 */
                public function __construct(private readonly \ArrayObject $seen) {}

                /**
                 * @param array<array-key, mixed> $options
                 */
                #[\Override]
                public function send(RequestInterface $request, array $options = []): ResponseInterface
                {
                    $this->seen->append($options);

                    return new Response(200, [], 'ok');
                }

                /**
                 * @param array<array-key, mixed> $options
                 */
                #[\Override]
                public function sendAsync(RequestInterface $request, array $options = []): PromiseInterface
                {
                    throw new \LogicException('No async request.');
                }

                /**
                 * @param array<array-key, mixed> $options
                 */
                #[\Override]
                public function request(string $method, mixed $uri, array $options = []): ResponseInterface
                {
                    throw new \LogicException('No convenience request.');
                }

                /**
                 * @param array<array-key, mixed> $options
                 */
                #[\Override]
                public function requestAsync(string $method, mixed $uri, array $options = []): PromiseInterface
                {
                    throw new \LogicException('No async convenience request.');
                }

                public function getConfig(?string $option = null): mixed
                {
                    return $option === null ? [] : null;
                }
            };
            $transport = new GuzzleTransport($client, $major, new VirtualClock(1_000.0));

            $reply = $transport->send(new Request('GET', 'http://127.0.0.1/v1.1/account', [], null, 40.0, 0.25));
            $options = $seen->getArrayCopy()[0] ?? self::fail('The request was not sent');

            self::assertSame(200, $reply->status);
            self::assertSame(40.0, $options['read_timeout'] ?? null, "Guzzle {$major} sends the request timeout as read_timeout");
            self::assertSame(40.0, $options['timeout'] ?? null);
            self::assertSame(40.0, $options['connect_timeout'] ?? null);
        }
    }

    public function testADefaultConstructedGuzzleClientGetsTheRequestTimeoutAsReadTimeout(): void
    {
        $client = new Client();
        $stack = $client->getConfig('handler');
        if (!$stack instanceof HandlerStack) {
            self::fail('A default Guzzle client has a handler stack.');
        }

        /** @var \ArrayObject<int, array<array-key, mixed>> $seen */
        $seen = new \ArrayObject();
        $stack->push(static function (callable $handler) use ($seen): callable {
            return static function (RequestInterface $request, array $options) use ($seen): PromiseInterface {
                $seen->append($options);

                return new FulfilledPromise(new Response(200, [], 'ok'));
            };
        });
        $transport = new GuzzleTransport($client, null, new VirtualClock(1_000.0));

        $reply = $transport->send(new Request('GET', 'http://127.0.0.1/v1.1/account', [], null, 45.0, 0.25));
        $options = $seen->getArrayCopy()[0] ?? self::fail('The request was not sent');

        self::assertSame(200, $reply->status);
        self::assertSame(45.0, $options['read_timeout'] ?? null);
        self::assertSame(45.0, $options['timeout'] ?? null);
        self::assertSame(45.0, $options['connect_timeout'] ?? null);
    }

    public function testGuzzle7StreamTimeoutWithoutANativeTimeoutTypeIsATimeoutAtTheRequestTimeout(): void
    {
        foreach ([[4.9, false], [5.0, true]] as [$elapsed, $timedOut]) {
            $clock = new VirtualClock(1_000.0);
            $client = new class($clock, $elapsed) implements GuzzleClientInterface {
                public function __construct(
                    private readonly VirtualClock $clock,
                    private readonly float $elapsed,
                ) {}

                /**
                 * @param array<array-key, mixed> $options
                 */
                #[\Override]
                public function send(RequestInterface $request, array $options = []): ResponseInterface
                {
                    $this->clock->sleep($this->elapsed);

                    throw new \RuntimeException('Operation timed out');
                }

                /**
                 * @param array<array-key, mixed> $options
                 */
                #[\Override]
                public function sendAsync(RequestInterface $request, array $options = []): PromiseInterface
                {
                    throw new \LogicException('No async request.');
                }

                /**
                 * @param array<array-key, mixed> $options
                 */
                #[\Override]
                public function request(string $method, mixed $uri, array $options = []): ResponseInterface
                {
                    throw new \LogicException('No convenience request.');
                }

                /**
                 * @param array<array-key, mixed> $options
                 */
                #[\Override]
                public function requestAsync(string $method, mixed $uri, array $options = []): PromiseInterface
                {
                    throw new \LogicException('No async convenience request.');
                }

                public function getConfig(?string $option = null): mixed
                {
                    return $option === null ? [] : null;
                }
            };
            $transport = new GuzzleTransport($client, 7, $clock);

            try {
                $transport->send(new Request('GET', 'http://127.0.0.1/v1.1/account', [], null, 5.0, 0.25));
                self::fail('A client that throws gives no response');
            } catch (TransportFailure $failure) {
                self::assertSame($timedOut, $failure->timedOut);
                self::assertStringContainsString('No response arrived', $failure->getMessage());
            }
        }
    }

    public function testSymfonyNativeGenericTransportExceptionAtTheRequestTimeoutIsATimeout(): void
    {
        foreach ([[4.9, false], [5.0, true]] as [$elapsed, $timedOut]) {
            $clock = new VirtualClock(1_000.0);
            $client = new class($clock, $elapsed) implements HttpClientInterface {
                public function __construct(
                    private readonly VirtualClock $clock,
                    private readonly float $elapsed,
                ) {}

                /**
                 * @param array<array-key, mixed> $options
                 */
                #[\Override]
                public function request(string $method, string $url, array $options = []): SymfonyResponse
                {
                    $this->clock->sleep($this->elapsed);

                    throw new SymfonyTransportException('Connection reset');
                }

                #[\Override]
                public function stream(iterable|SymfonyResponse $responses, ?float $timeout = null): ResponseStreamInterface
                {
                    throw new \LogicException('No stream is read.');
                }

                /**
                 * @param array<array-key, mixed> $options
                 */
                #[\Override]
                public function withOptions(array $options): static
                {
                    return $this;
                }
            };
            $transport = new SymfonyTransport($client, $clock);

            try {
                $transport->send(new Request('GET', 'http://127.0.0.1/v1.1/account', [], null, 5.0, 30.0));
                self::fail('A client that throws gives no response');
            } catch (TransportFailure $failure) {
                self::assertSame($timedOut, $failure->timedOut);
                self::assertStringContainsString('No response arrived', $failure->getMessage());
            }
        }
    }

    public function testTimeoutClassificationUsesNativeTypesAndCodes(): void
    {
        $request = new GuzzleRequest('GET', 'http://127.0.0.1/v1.1/account');
        $guzzle7Timeout = new class('cURL error 28') extends \RuntimeException {
            /**
             * @return array{errno: int}
             */
            public function getHandlerContext(): array
            {
                return ['errno' => 28];
            }
        };
        $guzzle7Reset = new class('Operation timed out') extends \RuntimeException {
            /**
             * @return array{errno: int}
             */
            public function getHandlerContext(): array
            {
                return ['errno' => 7];
            }
        };

        self::assertTrue(Wire::isTimeout($guzzle7Timeout));
        self::assertFalse(Wire::isTimeout($guzzle7Reset), 'Message text alone is not a timeout');
        self::assertTrue(Wire::isTimeout(new SymfonyTimeoutException('Operation timed out')));
        self::assertFalse(Wire::isTimeout(new SymfonyTransportException('Idle timeout reached')));
        if (\class_exists(TimeoutException::class)) {
            self::assertTrue(Wire::isTimeout(new TimeoutException('Operation timed out')));
        }
        if (\class_exists(NetworkTimeoutException::class)) {
            self::assertTrue(Wire::isTimeout(new NetworkTimeoutException('x', $request)));
        }
        self::assertTrue(Wire::isTimeout(new \RuntimeException('reset', 28)));
        self::assertFalse(Wire::isTimeout(new \RuntimeException('Operation timed out', 7)));
        self::assertTrue(Wire::isTimeout(new \RuntimeException('outer', 0, new SymfonyTimeoutException('inner'))));
    }

    public function testAPsrBodyReadsToEofAndCloses(): void
    {
        $eof = false;
        $closed = false;
        $stream = new FnStream([
            'eof' => static function () use (&$eof): bool {
                return $eof;
            },
            'read' => static function (int $length) use (&$eof): string {
                $eof = $length > 0;

                return 'abc';
            },
            'close' => static function () use (&$closed): void {
                $closed = true;
            },
        ]);
        $body = new PsrBody($stream);

        self::assertSame('abc', $body->read());
        self::assertNull($body->read());
        $body->close();
        self::assertTrue($closed);
    }

    public function testAPsrBodyReadFailureIsMappedAndClassified(): void
    {
        foreach ([
            [new \RuntimeException('Operation timed out', 28), true],
            [new \RuntimeException('connection reset', 7), false],
        ] as [$failure, $timedOut]) {
            $message = $failure->getMessage();
            $stream = new FnStream([
                'eof' => static fn (): bool => false,
                'read' => static function (int $length) use ($failure): string {
                    self::assertGreaterThan(0, $length);

                    throw $failure;
                },
                'close' => static function (): void {},
            ]);
            $body = new PsrBody($stream);

            try {
                $body->read();
                self::fail('A failing stream fails the read');
            } catch (BodyFailure $caught) {
                self::assertSame($timedOut, $caught->timedOut);
                self::assertStringContainsString("The response body broke: {$message}", $caught->getMessage());
                self::assertStringContainsString($failure::class, (string) $caught->getPrevious());
            }
        }
    }

    public function testAPsrBodyEofFailureAfterAReadIsMapped(): void
    {
        $calls = 0;
        $stream = new FnStream([
            'eof' => static function () use (&$calls): bool {
                ++$calls;
                if ($calls > 1) {
                    throw new \RuntimeException('Operation timed out', 28);
                }

                return false;
            },
            'read' => static function (int $length): string {
                self::assertGreaterThan(0, $length);

                return '';
            },
            'close' => static function (): void {},
        ]);
        $body = new PsrBody($stream);

        try {
            $body->read();
            self::fail('A failing eof fails the read');
        } catch (BodyFailure $caught) {
            self::assertTrue($caught->timedOut);
            self::assertStringContainsString('The response body broke: Operation timed out', $caught->getMessage());
        }
    }

    public function testASymfonyBodyEndsWhenTheChunkStreamRunsOut(): void
    {
        $body = $this->symfonyBody(static fn (SymfonyResponse $response): \Generator => self::chunks($response, self::chunk('x')));

        self::assertSame('x', $body->read());
        self::assertNull($body->read());
        $body->close();
    }

    /**
     * @param \Closure(SymfonyResponse): \Generator<SymfonyResponse, ChunkInterface> $chunks
     */
    private function symfonyBody(\Closure $chunks): SymfonyBody
    {
        $response = new MockResponse('');
        $client = new class($chunks) implements HttpClientInterface {
            /**
             * @param \Closure(SymfonyResponse): \Generator<SymfonyResponse, ChunkInterface> $chunks
             */
            public function __construct(private readonly \Closure $chunks) {}

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function request(string $method, string $url, array $options = []): SymfonyResponse
            {
                throw new \LogicException('The body test never sends a request.');
            }

            #[\Override]
            public function stream(iterable|SymfonyResponse $responses, ?float $timeout = null): ResponseStreamInterface
            {
                $response = $responses instanceof SymfonyResponse ? $responses : throw new \LogicException('One response expected.');

                return new ResponseStream(($this->chunks)($response));
            }

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function withOptions(array $options): static
            {
                return $this;
            }
        };

        return new SymfonyBody($client, $response, 5.0);
    }

    /**
     * @param \ArrayObject<int, array{method: string, url: string, options: array<array-key, mixed>}> $seen
     */
    private function symfonyClient(\ArrayObject $seen): HttpClientInterface
    {
        $first = self::chunk('', first: true);

        return new class($seen, $first) implements HttpClientInterface {
            /**
             * @param \ArrayObject<int, array{method: string, url: string, options: array<array-key, mixed>}> $seen
             */
            public function __construct(private readonly \ArrayObject $seen, private readonly ChunkInterface $first) {}

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function request(string $method, string $url, array $options = []): SymfonyResponse
            {
                $this->seen->append(['method' => $method, 'url' => $url, 'options' => $options]);

                return new MockResponse('');
            }

            #[\Override]
            public function stream(iterable|SymfonyResponse $responses, ?float $timeout = null): ResponseStreamInterface
            {
                $response = $responses instanceof SymfonyResponse ? $responses : throw new \LogicException('One response expected.');

                return new ResponseStream((function () use ($response): \Generator {
                    yield $response => $this->first;
                })());
            }

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function withOptions(array $options): static
            {
                return $this;
            }
        };
    }

    /**
     * @return \Generator<SymfonyResponse, ChunkInterface>
     */
    private static function chunks(SymfonyResponse $response, ChunkInterface ...$chunks): \Generator
    {
        foreach ($chunks as $chunk) {
            yield $response => $chunk;
        }
    }

    private static function chunk(string $content, bool $last = false, bool $timeout = false, ?\Throwable $failure = null, bool $first = false): ChunkInterface
    {
        return new class($content, $last, $timeout, $failure, $first) implements ChunkInterface {
            public function __construct(
                private readonly string $content,
                private readonly bool $last,
                private readonly bool $timeout,
                private readonly ?\Throwable $failure,
                private readonly bool $first,
            ) {}

            #[\Override]
            public function isTimeout(): bool
            {
                return $this->timeout;
            }

            #[\Override]
            public function isFirst(): bool
            {
                return $this->first;
            }

            #[\Override]
            public function isLast(): bool
            {
                return $this->last;
            }

            /**
             * @return null|array{0: int, 1: array<string, list<string>>}
             */
            #[\Override]
            public function getInformationalStatus(): ?array
            {
                return null;
            }

            #[\Override]
            public function getContent(): string
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return $this->content;
            }

            #[\Override]
            public function getOffset(): int
            {
                return 0;
            }

            #[\Override]
            public function getError(): ?string
            {
                return null;
            }
        };
    }
}
