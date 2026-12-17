<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Http\Transport\Transport;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Client\ClientInterface as PsrClient;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface as PsrResponse;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The `marker-header` httpClient of a scenario: a stack's client wrapped so that every request it sends carries
 * `X-Injected-Client: 1`, a header the SDK never sets, so it reaches the server only when the SDK sent through that
 * client.
 */
final class MarkerClients
{
    public const HEADER = 'X-Injected-Client';

    private function __construct() {}

    /**
     * A Guzzle client on the handler (or Guzzle's default handler), with a middleware that adds the header.
     *
     * @param null|callable(RequestInterface, array<string, mixed>): PromiseInterface $handler
     */
    public static function guzzle(?callable $handler = null): Client
    {
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::mapRequest(static fn (RequestInterface $request): RequestInterface => $request->withHeader(self::HEADER, '1')));

        return new Client(['handler' => $stack]);
    }

    /**
     * A Symfony client that adds the header to the options of each request.
     */
    public static function symfony(HttpClientInterface $inner): HttpClientInterface
    {
        return new class($inner) implements HttpClientInterface {
            use DecoratorTrait;

            /**
             * @param array<array-key, mixed> $options
             */
            #[\Override]
            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                $options['headers'] = [...(array) ($options['headers'] ?? []), MarkerClients::HEADER => '1'];

                return $this->client->request($method, $url, $options);
            }
        };
    }

    /**
     * A PSR-18 client that adds the header to each request.
     */
    public static function psr18(PsrClient $inner): PsrClient
    {
        return new readonly class($inner) implements PsrClient {
            public function __construct(private PsrClient $inner) {}

            #[\Override]
            public function sendRequest(RequestInterface $request): PsrResponse
            {
                return $this->inner->sendRequest($request->withHeader(MarkerClients::HEADER, '1'));
            }
        };
    }

    /**
     * A transport that adds the header to each request, for the in-process pass, which has no real client to wrap.
     */
    public static function transport(Transport $inner): Transport
    {
        return new readonly class($inner) implements Transport {
            public function __construct(private Transport $inner) {}

            #[\Override]
            public function hasKnownTimeout(): bool
            {
                return $this->inner->hasKnownTimeout();
            }

            #[\Override]
            public function send(Request $request): Reply
            {
                return $this->inner->send(new Request(
                    $request->method,
                    $request->url,
                    [...$request->headers, MarkerClients::HEADER => '1'],
                    $request->body,
                    $request->requestTimeout,
                    $request->bodyInactivityLimit,
                ));
            }
        };
    }
}
