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
        ];
        // The curl handler doesn't implement Guzzle's read_timeout, so bound each gap after the headers ourselves.
        $bound = static function (mixed $downloadSize, mixed $downloaded, mixed $uploadSize, mixed $uploaded) use (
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
            $downloadedBytes = \is_int($downloaded) ? $downloaded : 0;
            if ($lastDownload !== $downloadedBytes) {
                $lastDownload = $downloadedBytes;
                $lastAt = $now;

                return 0;
            }
            if ($lastAt > 0.0 && $now - $lastAt >= $limit * 0.9) {
                $timedOut = true;

                return 1;
            }

            return 0;
        };
        if ($major >= 8) {
            $options['progress'] = $bound;
        }

        if ($major < 8 && \defined('CURLOPT_LOW_SPEED_LIMIT') && \defined('CURLOPT_LOW_SPEED_TIME')) {
            $options['curl'] = [
                \constant('CURLOPT_LOW_SPEED_LIMIT') => 1,
                \constant('CURLOPT_LOW_SPEED_TIME') => \max(1, (int) \ceil(\min($request->timeToHeaders, $limit))),
            ];
            if (\defined('CURLOPT_NOPROGRESS') && \defined('CURLOPT_PROGRESSFUNCTION')) {
                $curlBound = static fn (mixed $resource, mixed $downloadSize, mixed $downloaded, mixed $uploadSize, mixed $uploaded): int => $bound($downloadSize, $downloaded, $uploadSize, $uploaded);
                $options['curl'][\constant('CURLOPT_NOPROGRESS')] = false;
                $options['curl'][\constant('CURLOPT_PROGRESSFUNCTION')] = $curlBound;
            }
        }

        try {
            $response = $this->client->send(
                new GuzzleRequest($request->method, $request->url, $request->headers, $request->body),
                $options,
            );
        } catch (\Exception|GuzzleException $failure) {
            $elapsed = $clock->monotonic() - $started;
            $message = $failure->getMessage();
            $ambiguousTimeout = $elapsed >= $request->timeToHeaders * 0.75
                && (\str_contains($message, 'Failed to open stream: HTTP request failed!')
                    || \str_contains($message, 'Connection refused for URI'));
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
