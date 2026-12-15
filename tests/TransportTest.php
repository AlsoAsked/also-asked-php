<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Http\Transport\PsrTransport;
use AlsoAsked\Api\Internal\Http\Transport\RequestBuildFailure;
use AlsoAsked\Api\Internal\Http\Transport\SymfonyBody;
use AlsoAsked\Api\Internal\Http\Transport\TransportFactory;
use AlsoAsked\Api\Internal\Http\Transport\TransportFailure;
use AlsoAsked\Api\Internal\Retry\Requester;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Time\SystemClock;
use AlsoAsked\Api\Internal\Tuning;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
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
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface as SymfonyResponse;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * @internal
 */
#[CoversClass(PsrTransport::class)]
#[CoversClass(SymfonyBody::class)]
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
     * @return \Generator<SymfonyResponse, ChunkInterface>
     */
    private static function chunks(SymfonyResponse $response, ChunkInterface ...$chunks): \Generator
    {
        foreach ($chunks as $chunk) {
            yield $response => $chunk;
        }
    }

    private static function chunk(string $content, bool $last = false): ChunkInterface
    {
        return new class($content, $last) implements ChunkInterface {
            public function __construct(private readonly string $content, private readonly bool $last) {}

            #[\Override]
            public function isTimeout(): bool
            {
                return false;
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
