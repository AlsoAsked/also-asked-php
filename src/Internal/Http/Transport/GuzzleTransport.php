<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Time\SystemClock;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Psr\Http\Message\ResponseInterface;

/**
 * Sends through a Guzzle client with no redirects, no HTTP errors and its native timeout options per request.
 *
 * `requestTimeout` maps to Guzzle's `timeout` and `connect_timeout`; the body inactivity limit maps to `read_timeout`
 * where the handler has one, and the reader bounds each gap without body bytes otherwise. The response body is
 * streamed so that limit applies while it arrives.
 *
 * @internal
 */
final class GuzzleTransport implements Transport
{
    /**
     * A transport over a Guzzle client.
     */
    public function __construct(private readonly ClientInterface $client) {}

    #[\Override]
    public function send(Request $request): Reply
    {
        $captured = null;
        $timedOut = false;
        $lastDownload = -1;
        $lastAt = 0.0;
        $limit = $request->bodyInactivityLimit;
        $clock = new SystemClock();
        $started = $clock->monotonic();
        $major = \defined(ClientInterface::class.'::MAJOR_VERSION')
            ? (int) \constant(ClientInterface::class.'::MAJOR_VERSION')
            : 7;
        $options = [
            'allow_redirects' => false,
            'http_errors' => false,
            'stream' => true,
            'decode_content' => 'gzip',
            'connect_timeout' => $request->timeToHeaders,
            'timeout' => $request->timeToHeaders,
            'read_timeout' => $limit,
            'on_headers' => static function (ResponseInterface $response) use (&$captured): void {
                $captured = $response;
            },
            // The curl handler doesn't implement Guzzle's read_timeout, so bound each gap after the headers ourselves.
            'progress' => static function (int $downloadSize, int $downloaded, int $uploadSize, int $uploaded) use (
                &$captured,
                &$timedOut,
                &$lastDownload,
                &$lastAt,
                $limit,
                $clock,
            ): int {
                if ($captured === null) {
                    return 0;
                }
                $now = $clock->monotonic();
                if ($lastDownload !== $downloaded) {
                    $lastDownload = $downloaded;
                    $lastAt = $now;

                    return 0;
                }
                if ($lastAt > 0.0 && $now - $lastAt > $limit) {
                    $timedOut = true;

                    return 1;
                }

                return 0;
            },
        ];

        if ($major < 8 && \defined('CURLOPT_LOW_SPEED_LIMIT') && \defined('CURLOPT_LOW_SPEED_TIME')) {
            $options['curl'] = [
                \constant('CURLOPT_LOW_SPEED_LIMIT') => 1,
                \constant('CURLOPT_LOW_SPEED_TIME') => \max(1, (int) \ceil(\min($request->timeToHeaders, $limit))),
            ];
        }

        try {
            $response = $this->client->send(
                new GuzzleRequest($request->method, $request->url, $request->headers, $request->body),
                $options,
            );
        } catch (\Exception|GuzzleException $failure) {
            $ambiguousTimeout = \str_contains($failure->getMessage(), 'Failed to open stream: HTTP request failed!')
                && $clock->monotonic() - $started >= $request->timeToHeaders * 0.75;
            $isTimeout = $timedOut || Wire::looksLikeTimeout($failure) || $ambiguousTimeout;
            if ($captured !== null) {
                return new Reply(
                    $captured->getStatusCode(),
                    self::headers($captured),
                    new BrokenBody($failure, $isTimeout),
                );
            }

            throw new TransportFailure(
                'No response arrived: '.$failure->getMessage(),
                $isTimeout,
                $failure,
            );
        }

        return new Reply(
            $response->getStatusCode(),
            self::headers($response),
            new PsrBody($response->getBody()),
        );
    }

    /**
     * The response headers, restoring a Content-Encoding Guzzle removed for a coding it doesn't decode.
     *
     * @return list<array{string, string}>
     */
    private static function headers(ResponseInterface $response): array
    {
        $pairs = Wire::pairs($response->getHeaders());
        foreach ($pairs as &$pair) {
            if (\strtolower($pair[0]) === 'x-encoded-content-encoding'
                && !\in_array(\strtolower(\trim($pair[1])), ['gzip', 'deflate'], true)
            ) {
                $pair[0] = 'Content-Encoding';
            }
        }

        return $pairs;
    }
}
