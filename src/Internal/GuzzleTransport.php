<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Sends through a Guzzle client with no redirects, no HTTP errors and the SDK's timeouts per request.
 *
 * The client the SDK builds names its handler: curl when ext-curl is loaded, otherwise the stream handler. Neither
 * Guzzle option bounds the time to the response headers apart from the body, so a curl request carries a progress
 * callback that stops it when no headers have arrived after `requestTimeout` or no body bytes after the inactivity
 * limit, and a stream request sets the body's inactivity limit on its socket once the headers are in. An injected
 * client gets only the options every handler accepts.
 *
 * @internal
 */
final class GuzzleTransport implements Transport
{
    public function __construct(private readonly ClientInterface $client, private readonly bool $curl) {}

    #[\Override]
    public function send(Request $request): Reply
    {
        $headers = $request->headers;
        if (\function_exists('inflate_init')) {
            $headers['Accept-Encoding'] = 'gzip';
        }
        $started = \hrtime(true);
        $captured = null;
        $headersAt = null;
        $options = [
            'allow_redirects' => false,
            'http_errors' => false,
            'stream' => true,
            'decode_content' => false,
            'connect_timeout' => $request->timeToHeaders,
            'read_timeout' => $request->timeToHeaders,
            'on_headers' => static function (ResponseInterface $response) use (&$captured, &$headersAt): void {
                $captured = $response;
                $headersAt = \hrtime(true);
            },
        ];
        if ($request->totalLimit !== null) {
            $options['timeout'] = \max(0.001, $request->totalLimit);
        }
        if ($this->curl) {
            $lastBytes = 0;
            $lastChange = $started;
            $options['progress'] = static function (mixed $downloadTotal, mixed $downloaded) use (&$headersAt, &$lastBytes, &$lastChange, $started, $request): void {
                $now = \hrtime(true);
                if ($headersAt === null) {
                    if (($now - $started) / 1e9 > $request->timeToHeaders) {
                        throw new GuzzleTimeout('No response headers arrived within '.$request->timeToHeaders.' seconds');
                    }

                    return;
                }
                if ($downloaded !== $lastBytes) {
                    $lastBytes = $downloaded;
                    $lastChange = $now;
                } elseif (($now - $lastChange) / 1e9 > $request->bodyInactivityLimit) {
                    throw new GuzzleTimeout('No body bytes arrived within '.$request->bodyInactivityLimit.' seconds');
                }
            };
            $options['curl'] = [
                CURLOPT_LOW_SPEED_LIMIT => 1,
                CURLOPT_LOW_SPEED_TIME => \max(1, (int) \ceil(\max($request->timeToHeaders, $request->bodyInactivityLimit))),
            ];
        }

        try {
            $response = $this->client->send(
                new GuzzleRequest($request->method, $request->url, $headers, $request->body),
                $options,
            );
        } catch (\Exception|GuzzleException|GuzzleTimeout $failure) {
            $elapsed = (\hrtime(true) - $started) / 1e9;
            $timedOut = $failure instanceof GuzzleTimeout || self::isTimeout($failure, $elapsed, $headersAt === null ? $request->timeToHeaders : $request->bodyInactivityLimit);
            if ($captured instanceof ResponseInterface) {
                return new Reply($captured->getStatusCode(), self::pairs($captured), new BrokenBody($failure, $timedOut));
            }

            throw new TransportFailure('No response arrived: '.$failure->getMessage(), $timedOut, $failure);
        }

        return new Reply(
            $response->getStatusCode(),
            self::pairs($response),
            new PsrBody(self::withBodyTimeout($response, $request->bodyInactivityLimit), $request->bodyInactivityLimit),
        );
    }

    /**
     * @return list<array{string, string}>
     */
    private static function pairs(ResponseInterface $response): array
    {
        $pairs = [];
        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $pairs[] = [(string) $name, $value];
            }
        }

        return $pairs;
    }

    /**
     * Once the headers are in, a stream handler's socket reads wait for the body inactivity limit.
     */
    private static function withBodyTimeout(ResponseInterface $response, float $limit): StreamInterface
    {
        $body = $response->getBody();
        $meta = $body->getMetadata();
        $type = \is_array($meta) ? $meta['stream_type'] ?? '' : '';
        $wrapper = \is_array($meta) ? $meta['wrapper_type'] ?? '' : '';
        if (!\is_array($meta) || (!\str_contains(\is_string($type) ? $type : '', 'socket') && $wrapper !== 'http')) {
            return $body;
        }
        $resource = $body->detach();
        if (!\is_resource($resource)) {
            return $body;
        }
        @\stream_set_timeout($resource, (int) \floor($limit), (int) (\fmod($limit, 1.0) * 1_000_000));

        return Utils::streamFor($resource);
    }

    private static function isTimeout(\Throwable $failure, float $elapsed, float $limit): bool
    {
        return $elapsed >= $limit * 0.9 || \preg_match('/timed out|timeout|too slow/i', $failure->getMessage()) === 1;
    }
}
