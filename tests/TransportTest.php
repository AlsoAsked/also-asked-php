<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Http\Transport\GuzzleTransport;
use AlsoAsked\Api\Internal\Http\Transport\PsrBody;
use AlsoAsked\Api\Internal\Http\Transport\PsrTransport;
use AlsoAsked\Api\Internal\Http\Transport\RequestBuildFailure;
use AlsoAsked\Api\Internal\Http\Transport\SymfonyBody;
use AlsoAsked\Api\Internal\Http\Transport\SymfonyTransport;
use AlsoAsked\Api\Internal\Http\Transport\TransportFactory;
use AlsoAsked\Api\Internal\Http\Transport\TransportFailure;
use AlsoAsked\Api\Internal\Retry\Requester;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Time\SystemClock;
use AlsoAsked\Api\Internal\Tuning;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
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

        self::assertInstanceOf(PsrTransport::class, TransportFactory::create($client));
    }

    public function testASymfonyClientGetsASymfonyTransportAndNoClientGetsGuzzle(): void
    {
        /** @var \ArrayObject<int, array{method: string, url: string, options: array<array-key, mixed>}> $seen */
        $seen = new \ArrayObject();
        self::assertInstanceOf(SymfonyTransport::class, TransportFactory::create($this->symfonyClient($seen)));
        self::assertInstanceOf(GuzzleTransport::class, TransportFactory::create(null));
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
        $transport = new PsrTransport($client, new HttpFactory(), new HttpFactory(), new SystemClock());
        $request = new Request('POST', 'http://127.0.0.1/v1.1/search', ['X-Test' => '1'], '{}', 5.0, 5.0, null);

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
        $transport = new PsrTransport($http, $requests, new HttpFactory(), new SystemClock());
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
            ['Operation timed out', true],
            ['connection reset', false],
        ] as [$message, $timedOut]) {
            $failure = new class($message) extends \RuntimeException implements TransportExceptionInterface {};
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

    public function testASymfonyTransportPassesTheSdkOptionsToTheClient(): void
    {
        /** @var \ArrayObject<int, array{method: string, url: string, options: array<array-key, mixed>}> $seen */
        $seen = new \ArrayObject();
        $transport = new SymfonyTransport($this->symfonyClient($seen), new SystemClock());

        $reply = $transport->send(new Request('POST', 'http://127.0.0.1/v1.1/search', ['X-Api-Key' => 'key'], '{}', 5.0, 6.0, 10.0));
        $first = $seen->getArrayCopy()[0] ?? self::fail('The request was not sent');
        $options = $first['options'];
        self::assertSame('POST', $first['method']);
        self::assertSame('http://127.0.0.1/v1.1/search', $first['url']);
        self::assertSame(['X-Api-Key' => 'key'], $options['headers'] ?? null);
        self::assertSame(0, $options['max_redirects'] ?? null);
        self::assertSame(5.0, $options['timeout'] ?? null);
        self::assertFalse($options['buffer'] ?? null);
        self::assertSame(10.0, $options['max_duration'] ?? null);
        self::assertSame('{}', $options['body'] ?? null);
        self::assertSame(200, $reply->status);

        $transport->send(new Request('GET', 'http://127.0.0.1/v1.1/account', [], null, 3.5, 30.0, null));
        $second = $seen->getArrayCopy()[1] ?? self::fail('The second request was not sent');
        self::assertSame(3.5, $second['options']['timeout'] ?? null);
        self::assertArrayNotHasKey('max_duration', $second['options']);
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
        $transport = new SymfonyTransport($client, new SystemClock());

        try {
            $transport->send(new Request('GET', 'http://127.0.0.1/v1.1/account', [], null, 5.0, 30.0, null));
            self::fail('A client that throws gives no response');
        } catch (TransportFailure $failure) {
            self::assertStringContainsString('connection refused', $failure->getMessage());
            self::assertFalse($failure->timedOut);
        }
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
        $body = new PsrBody($stream, 5.0, new SystemClock());

        self::assertSame('abc', $body->read());
        self::assertNull($body->read());
        $body->close();
        self::assertTrue($closed);
    }

    public function testAPsrBodyReadFailureIsMappedAndClassified(): void
    {
        foreach ([
            ['Operation timed out', true],
            ['connection reset', false],
        ] as [$message, $timedOut]) {
            $stream = new FnStream([
                'eof' => static fn (): bool => false,
                'read' => static function (int $length) use ($message): string {
                    self::assertGreaterThan(0, $length);

                    throw new \RuntimeException($message);
                },
                'close' => static function (): void {},
            ]);
            $body = new PsrBody($stream, 5.0, new SystemClock());

            try {
                $body->read();
                self::fail('A failing stream fails the read');
            } catch (BodyFailure $caught) {
                self::assertSame($timedOut, $caught->timedOut);
                self::assertStringContainsString("The response body broke: {$message}", $caught->getMessage());
                self::assertStringContainsString('RuntimeException', (string) $caught->getPrevious());
            }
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

        return new SymfonyBody($client, $response, 5.0, new SystemClock());
    }

    /**
     * @param \ArrayObject<int, array{method: string, url: string, options: array<array-key, mixed>}> $seen
     */
    private function symfonyClient(\ArrayObject $seen): HttpClientInterface
    {
        return new class($seen) implements HttpClientInterface {
            /**
             * @param \ArrayObject<int, array{method: string, url: string, options: array<array-key, mixed>}> $seen
             */
            public function __construct(private readonly \ArrayObject $seen) {}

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
                throw new \LogicException('No stream is read here.');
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

    private static function chunk(string $content, bool $last = false, bool $timeout = false, ?\Throwable $failure = null): ChunkInterface
    {
        return new class($content, $last, $timeout, $failure) implements ChunkInterface {
            public function __construct(
                private readonly string $content,
                private readonly bool $last,
                private readonly bool $timeout,
                private readonly ?\Throwable $failure,
            ) {}

            #[\Override]
            public function isTimeout(): bool
            {
                return $this->timeout;
            }

            #[\Override]
            public function isFirst(): bool
            {
                return false;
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
