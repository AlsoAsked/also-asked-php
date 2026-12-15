<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Time\Clock;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Sends through any PSR-18 client, which owns its timeouts and redirects.
 *
 * @internal
 */
final class PsrTransport implements Transport
{
    public function __construct(
        private readonly ClientInterface $client,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
        private readonly Clock $clock,
    ) {}

    #[\Override]
    public function send(Request $request): Reply
    {
        try {
            $psr = $this->request($request);
        } catch (\Exception $failure) {
            throw self::buildFailure($failure);
        }

        $started = $this->clock->monotonic();

        try {
            $response = $this->client->sendRequest($psr);
        } catch (ClientExceptionInterface|\Exception $failure) {
            throw new TransportFailure(
                'No response arrived: '.$failure->getMessage(),
                Wire::looksLikeTimeout($failure, $this->clock->monotonic() - $started, $request->timeToHeaders),
                $failure,
            );
        }

        return new Reply(
            $response->getStatusCode(),
            Wire::pairs($response->getHeaders()),
            new PsrBody($response->getBody(), $request->bodyInactivityLimit, $this->clock),
        );
    }

    /**
     * The internal failure of a PSR-17 factory that couldn't build the request.
     */
    private static function buildFailure(\Exception $failure): RequestBuildFailure
    {
        return new RequestBuildFailure($failure::class, $failure->getMessage(), (int) $failure->getCode());
    }

    /**
     * Build the PSR-7 request through the PSR-17 factories.
     */
    private function request(Request $request): RequestInterface
    {
        $psr = $this->requests->createRequest($request->method, $request->url);
        foreach ($request->headers as $name => $value) {
            $psr = $psr->withHeader($name, $value);
        }
        if ($request->body !== null) {
            $psr = $psr->withBody($this->streams->createStream($request->body));
        }

        return $psr;
    }
}
