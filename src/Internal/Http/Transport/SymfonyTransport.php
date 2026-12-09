<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends through a Symfony HttpClientInterface with no redirects and `timeout` as the inactivity limit.
 *
 * @internal
 */
final class SymfonyTransport implements Transport
{
    public function __construct(private readonly HttpClientInterface $client) {}

    #[\Override]
    public function send(Request $request): Reply
    {
        $options = [
            'headers' => $request->headers,
            'max_redirects' => 0,
            'timeout' => $request->timeToHeaders,
            'buffer' => false,
        ];
        if ($request->totalLimit !== null) {
            $options['max_duration'] = \max(0.001, $request->totalLimit);
        }
        if ($request->body !== null) {
            $options['body'] = $request->body;
        }

        $started = \hrtime(true);

        try {
            $response = $this->client->request($request->method, $request->url, $options);
            $status = $response->getStatusCode();
            $pairs = Wire::pairs($response->getHeaders(false));
        } catch (\Exception|TransportExceptionInterface $failure) {
            $elapsed = (\hrtime(true) - $started) / 1e9;

            throw new TransportFailure(
                'No response arrived: '.$failure->getMessage(),
                Wire::looksLikeTimeout($failure, $elapsed, $request->timeToHeaders),
                $failure,
            );
        }

        return new Reply($status, $pairs, new SymfonyBody($this->client, $response, $request->bodyInactivityLimit));
    }
}
