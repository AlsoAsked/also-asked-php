<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Time\Clock;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends through a Symfony HttpClientInterface with no redirects and `timeout` as the inactivity limit.
 *
 * @internal
 */
final class SymfonyTransport implements Transport
{
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly Clock $clock,
    ) {}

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

        $started = $this->clock->monotonic();

        try {
            $response = $this->client->request($request->method, $request->url, $options);
            $status = $response->getStatusCode();
            $pairs = self::decodedHeaders(Wire::pairs($response->getHeaders(false)));
        } catch (\Exception|TransportExceptionInterface $failure) {
            throw new TransportFailure(
                'No response arrived: '.$failure->getMessage(),
                Wire::looksLikeTimeout($failure, $this->clock->monotonic() - $started, $request->timeToHeaders),
                $failure,
            );
        }

        return new Reply(
            $status,
            $pairs,
            new SymfonyBody($this->client, $response, $request->bodyInactivityLimit, $this->clock),
        );
    }

    /**
     * The response headers without the gzip Content-Encoding and its encoded Content-Length, since Symfony's response
     * stream inflates the body but keeps those headers.
     *
     * @param list<array{string, string}> $pairs
     *
     * @return list<array{string, string}>
     */
    private static function decodedHeaders(array $pairs): array
    {
        $gzip = false;
        foreach ($pairs as $pair) {
            if (\strtolower($pair[0]) === 'content-encoding' && \strtolower(\trim($pair[1])) === 'gzip') {
                $gzip = true;

                break;
            }
        }
        if (!$gzip) {
            return $pairs;
        }

        $out = [];
        foreach ($pairs as $pair) {
            $name = \strtolower($pair[0]);
            if ($name === 'content-encoding') {
                $out[] = ['x-encoded-content-encoding', $pair[1]];
            } elseif ($name !== 'content-length') {
                $out[] = $pair;
            }
        }

        return $out;
    }
}
