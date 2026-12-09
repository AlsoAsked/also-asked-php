<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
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
 * client gets the options every handler accepts, plus the header-phase `progress` callback on Guzzle 8; on Guzzle 7
 * only `deadline` bounds its wait for the headers.
 *
 * @internal
 */
final class GuzzleTransport implements Transport
{
    /** curl reports progress about once a second, so a limit is applied up to half a second early, which keeps the call within a second and a half of it. */
    private const TICK = 0.5;

    /**
     * @param null|bool $curl true for the curl handler and false for the stream handler, when the SDK built the client
     *                        or the caller said so; null for an injected client whose handler isn't known
     */
    private readonly int $major;

    public function __construct(private readonly ClientInterface $client, private readonly ?bool $curl)
    {
        $this->major = (int) \constant(ClientInterface::class.'::MAJOR_VERSION');
    }

    #[\Override]
    public function send(Request $request): Reply
    {
        $started = \hrtime(true);
        $captured = null;
        $headersAt = null;
        $stopped = false;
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
        $major = $this->major;
        if ($this->curl === false && $major < 8) {
            // Guzzle 7's stream handler reads `timeout` as the idle limit of the header phase.
            $options['timeout'] = $request->timeToHeaders;
        }
        // Guzzle 8 stops a transfer of either handler when its `progress` callback throws, so a client of unknown
        // handler gets that bound too; Guzzle 7 ignores what `progress` returns, which only the curl options can use.
        if ($this->curl === true || ($this->curl === null && $major >= 8)) {
            $lastBytes = 0;
            $lastChange = $started;
            $expired = static function (mixed $downloaded) use (&$headersAt, &$lastBytes, &$lastChange, &$stopped, $started, $request): bool {
                $now = \hrtime(true);
                if ($headersAt === null) {
                    $stopped = ($now - $started) / 1e9 >= $request->timeToHeaders - self::TICK;
                } elseif ($downloaded !== $lastBytes) {
                    $lastBytes = $downloaded;
                    $lastChange = $now;
                } else {
                    $stopped = ($now - $lastChange) / 1e9 >= $request->bodyInactivityLimit - self::TICK;
                }

                return $stopped;
            };
            if ($major >= 8) {
                $options['progress'] = static function (mixed $downloadTotal, mixed $downloaded) use ($expired): void {
                    if ($expired($downloaded)) {
                        throw new \RuntimeException('The transfer outlived its limit');
                    }
                };
            }
            if ($this->curl === true) {
                $options['curl'] = [
                    CURLOPT_LOW_SPEED_LIMIT => 1,
                    CURLOPT_LOW_SPEED_TIME => \max(1, (int) \ceil(\max($request->timeToHeaders, $request->bodyInactivityLimit))),
                ];
                if ($major < 8) {
                    $options['curl'][CURLOPT_NOPROGRESS] = false;
                    $options['curl'][CURLOPT_PROGRESSFUNCTION] = static fn (mixed $handle, mixed $downloadTotal, mixed $downloaded): int => $expired($downloaded) ? 1 : 0;
                }
            }
        }

        try {
            $response = $this->client->send(
                new GuzzleRequest($request->method, $request->url, $request->headers, $request->body),
                $options,
            );
        } catch (\Exception|GuzzleException $failure) {
            $elapsed = (\hrtime(true) - $started) / 1e9;
            $timedOut = $stopped || Wire::looksLikeTimeout($failure, $elapsed, $headersAt === null ? $request->timeToHeaders : $request->bodyInactivityLimit);
            if ($captured instanceof ResponseInterface) {
                return new Reply($captured->getStatusCode(), Wire::pairs($captured->getHeaders()), new BrokenBody($failure, $timedOut));
            }

            throw new TransportFailure('No response arrived: '.$failure->getMessage(), $timedOut, $failure);
        }

        return new Reply(
            $response->getStatusCode(),
            Wire::pairs($response->getHeaders()),
            new PsrBody(self::withBodyTimeout($response, $request->bodyInactivityLimit), $request->bodyInactivityLimit),
        );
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
}
