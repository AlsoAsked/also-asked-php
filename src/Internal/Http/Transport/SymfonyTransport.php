<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Internal\Time\SystemClock;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Sends through a Symfony HttpClientInterface with no redirects, `timeout` as the per-attempt limit and
 * `max_duration` as the total limit.
 *
 * @internal
 */
final class SymfonyTransport implements Transport
{
    private readonly Clock $clock;

    public function __construct(
        private readonly HttpClientInterface $client,
        ?Clock $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    #[\Override]
    public function hasKnownTimeout(): bool
    {
        return true;
    }

    #[\Override]
    public function send(Request $request): Reply
    {
        $startedAt = $this->clock->monotonic();
        $options = [
            'headers' => $request->headers,
            'max_redirects' => 0,
            'timeout' => $request->requestTimeout,
            'max_duration' => $request->requestTimeout,
            'buffer' => false,
        ];
        if ($request->body !== null) {
            $options['body'] = $request->body;
        }

        try {
            $response = $this->client->request($request->method, $request->url, $options);
            if (!$this->headersArrived($response, $request->requestTimeout)) {
                throw new TransportFailure('No response arrived: timed out waiting for the response headers', true);
            }
            $status = $response->getStatusCode();
            $pairs = self::decodedHeaders(Wire::pairs($response->getHeaders(false)));
        } catch (TransportFailure $failure) {
            throw $failure;
        } catch (\Exception|TransportExceptionInterface $failure) {
            throw new TransportFailure(
                'No response arrived: '.$failure->getMessage(),
                Wire::isTimeout($failure)
                    || ($request->requestTimeout > 0 && $this->clock->monotonic() - $startedAt >= $request->requestTimeout),
                $failure,
            );
        }

        return new Reply(
            $status,
            $pairs,
            new SymfonyBody($this->client, $response, $request->bodyInactivityLimit),
        );
    }

    /**
     * Wait for the response headers under the attempt timeout, using Symfony's native timeout chunks.
     *
     * @throws TransportExceptionInterface when the response fails before its headers
     */
    private function headersArrived(ResponseInterface $response, float $timeout): bool
    {
        foreach ($this->client->stream($response, $timeout) as $chunk) {
            if ($chunk->isTimeout()) {
                return false;
            }
            if ($chunk->isFirst()) {
                return true;
            }
        }

        return true;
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
