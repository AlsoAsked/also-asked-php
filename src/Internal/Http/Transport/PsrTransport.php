<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Internal\Time\SystemClock;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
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
        private readonly Clock $clock = new SystemClock(),
    ) {}

    #[\Override]
    public function send(Request $request): Reply
    {
        $psr = $this->requests->createRequest($request->method, $request->url);
        foreach ($request->headers as $name => $value) {
            $psr = $psr->withHeader($name, $value);
        }
        if ($request->body !== null) {
            $psr = $psr->withBody($this->streams->createStream($request->body));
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
}
