<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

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
    ) {}

    #[\Override]
    public function send(Request $request): Reply
    {
        $headers = $request->headers;
        if (\function_exists('inflate_init')) {
            $headers['Accept-Encoding'] = 'gzip';
        }
        $psr = $this->requests->createRequest($request->method, $request->url);
        foreach ($headers as $name => $value) {
            $psr = $psr->withHeader($name, $value);
        }
        if ($request->body !== null) {
            $psr = $psr->withBody($this->streams->createStream($request->body));
        }

        $started = \hrtime(true);

        try {
            $response = $this->client->sendRequest($psr);
        } catch (ClientExceptionInterface|\Exception $failure) {
            $elapsed = (\hrtime(true) - $started) / 1e9;

            throw new TransportFailure(
                'No response arrived: '.$failure->getMessage(),
                $elapsed >= $request->timeToHeaders * 0.9 || \preg_match('/timed out|timeout|too slow/i', $failure->getMessage()) === 1,
                $failure,
            );
        }
        $pairs = [];
        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $pairs[] = [(string) $name, $value];
            }
        }

        return new Reply($response->getStatusCode(), $pairs, new PsrBody($response->getBody(), $request->bodyInactivityLimit));
    }
}
