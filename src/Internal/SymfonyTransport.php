<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends through a Symfony HttpClientInterface with no redirects and `timeout` as the inactivity limit.
 *
 * @internal
 */
final class SymfonyTransport implements Transport
{
    public function __construct(private readonly HttpClientInterface $client) {}

    public function send(Request $request): Reply
    {
        $headers = $request->headers;
        if (\function_exists('inflate_init')) {
            $headers['Accept-Encoding'] = 'gzip';
        }
        $options = [
            'headers' => $headers,
            'max_redirects' => 0,
            'timeout' => $request->timeToHeaders,
            'buffer' => false,
        ];
        if ($request->totalLimit !== null) {
            $options['max_duration'] = max(0.001, $request->totalLimit);
        }
        if ($request->body !== null) {
            $options['body'] = $request->body;
        }

        $started = hrtime(true);

        try {
            $response = $this->client->request($request->method, $request->url, $options);
            $status = $response->getStatusCode();
            $pairs = [];
            foreach ($response->getHeaders(false) as $name => $values) {
                foreach ($values as $value) {
                    $pairs[] = [(string) $name, $value];
                }
            }
        } catch (TransportExceptionInterface $failure) {
            $elapsed = (hrtime(true) - $started) / 1e9;

            throw new TransportFailure(
                'No response arrived: '.$failure->getMessage(),
                $elapsed >= $request->timeToHeaders * 0.9 || preg_match('/timed out|timeout|too slow/i', $failure->getMessage()) === 1,
                $failure,
            );
        }

        return new Reply($status, $pairs, new SymfonyBody($this->client, $response, $request->bodyInactivityLimit));
    }
}
