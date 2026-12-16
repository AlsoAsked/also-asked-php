<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Time\Clock;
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
 * client gets the options every handler accepts, plus the header-phase `progress` callback on Guzzle 8 and the curl
 * options on Guzzle 7, which the stream handler ignores; so an injected Guzzle 7 client on its stream handler waits
 * for the headers as long as PHP's `default_socket_timeout` allows (60 seconds without bytes by default), or its own
 * `timeout`, within `deadline`.
 *
 * @internal
 */
final class GuzzleTransport implements Transport
{
    private readonly int $major;

    /**
     * A transport over a Guzzle client.
     *
     * @param null|bool $curl true for the curl handler and false for the stream handler, when the SDK built the client
     *                        or the caller said so; null for an injected client whose handler isn't known
     */
    public function __construct(
        private readonly ClientInterface $client,
        private readonly ?bool $curl,
        private readonly Clock $clock,
    ) {
        $this->major = (int) \constant(ClientInterface::class.'::MAJOR_VERSION');
    }

    #[\Override]
    public function send(Request $request): Reply
    {
        $transfer = new GuzzleTransfer($this->clock, $request->timeToHeaders, $request->bodyInactivityLimit);

        try {
            $response = $this->client->send(
                new GuzzleRequest($request->method, $request->url, $request->headers, $request->body),
                $this->options($request, $transfer),
            );
        } catch (\Exception|GuzzleException $failure) {
            return $this->broken($failure, $transfer);
        }

        return new Reply(
            $response->getStatusCode(),
            self::headers($response),
            new PsrBody(
                self::withBodyTimeout($response, $request->bodyInactivityLimit),
                $request->bodyInactivityLimit,
                $this->clock,
            ),
        );
    }

    /**
     * The reply of a transfer that broke after its headers arrived, or the failure of one that broke before.
     *
     * @throws TransportFailure
     */
    private function broken(\Throwable $failure, GuzzleTransfer $transfer): Reply
    {
        $timedOut = $transfer->timedOut($failure);
        $captured = $transfer->captured();
        if ($captured !== null) {
            return new Reply(
                $captured->getStatusCode(),
                self::headers($captured),
                new BrokenBody($failure, $timedOut),
            );
        }

        throw new TransportFailure('No response arrived: '.$failure->getMessage(), $timedOut, $failure);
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

    /**
     * The `stream` option, set only for the stream handler so that a client of unknown handler stays on curl.
     *
     * @return array{stream: true}|array{}
     */
    private function streamOption(): array
    {
        return $this->curl === false ? ['stream' => true] : [];
    }

    /**
     * The Guzzle options of one request.
     *
     * The ones every handler accepts, then the limits this client's handler can hold.
     *
     * @return array{
     *     allow_redirects: false,
     *     http_errors: false,
     *     stream?: true,
     *     decode_content: 'gzip',
     *     connect_timeout: float,
     *     read_timeout: float,
     *     on_headers: \Closure(ResponseInterface): void,
     *     timeout?: float,
     *     progress?: \Closure(mixed, mixed): void,
     *     curl?: array<int, mixed>,
     * }
     */
    private function options(Request $request, GuzzleTransfer $transfer): array
    {
        $options = [
            'allow_redirects' => false,
            'http_errors' => false,
            ...$this->streamOption(),
            'decode_content' => 'gzip',
            'connect_timeout' => $request->timeToHeaders,
            'read_timeout' => $request->timeToHeaders,
            'on_headers' => $transfer->headersArrived(...),
        ];
        if ($request->totalLimit !== null) {
            $options['timeout'] = \max(0.001, $request->totalLimit);
        }
        if ($this->curl === false && $this->major < 8) {
            // Guzzle 7's stream handler reads `timeout` as the idle limit of the header phase.
            $options['timeout'] = $request->timeToHeaders;
        }

        // Guzzle 8 stops a transfer of either handler when its `progress` callback throws, so a client of unknown
        // handler gets that bound too. Guzzle 7 ignores what `progress` returns, so a client of unknown handler or a
        // curl one gets the curl options instead, which the stream handler ignores.
        return $options + $this->boundOptions($request, $transfer);
    }

    /**
     * The options that stop a transfer outliving its limits, as far as the client's handler can hold them.
     *
     * @return array{progress?: \Closure(mixed, mixed): void, curl?: array<int, mixed>}
     */
    private function boundOptions(Request $request, GuzzleTransfer $transfer): array
    {
        $bound = [];
        if ($this->major >= 8 && $this->curl !== false) {
            $bound['progress'] = self::progressCallback($transfer);
        }
        $curl = $this->curl === true || ($this->curl === null && $this->major < 8 && \extension_loaded('curl'));
        if ($curl) {
            $bound['curl'] = $this->curlOptions($request, $transfer) + $this->clientCurlOptions();
        }

        return $bound;
    }

    /**
     * The `curl` option the client was built with, which a request's own `curl` option would replace.
     *
     * @return array<int, mixed>
     */
    private function clientCurlOptions(): array
    {
        $own = \method_exists($this->client, 'getConfig') ? $this->client->getConfig('curl') : null;

        return \is_array($own) ? \array_filter($own, 'is_int', ARRAY_FILTER_USE_KEY) : [];
    }

    /**
     * The Guzzle 8 progress callback, which stops a transfer by throwing once it has outlived its limit.
     *
     * @return \Closure(mixed, mixed): void
     */
    private static function progressCallback(GuzzleTransfer $transfer): \Closure
    {
        return static function (mixed $downloadTotal, mixed $downloaded) use ($transfer): void {
            if ($transfer->shouldStop($downloaded)) {
                throw new \RuntimeException('The transfer outlived its limit');
            }
        };
    }

    /**
     * The curl options that stop a transfer outliving its limits.
     *
     * They are a low-speed cutoff, and on Guzzle 7 a progress function.
     *
     * @return array<int, mixed>
     */
    private function curlOptions(Request $request, GuzzleTransfer $transfer): array
    {
        $options = [
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => \max(
                1,
                (int) \ceil(\max($request->timeToHeaders, $request->bodyInactivityLimit)),
            ),
        ];
        if ($this->major < 8) {
            $options[CURLOPT_NOPROGRESS] = false;
            $options[CURLOPT_PROGRESSFUNCTION] = self::curlProgress($transfer);
        }

        return $options;
    }

    /**
     * The progress function of Guzzle 7's curl handler, which curl stops the transfer on by returning 1.
     *
     * @return \Closure(mixed, mixed, mixed): int
     */
    private static function curlProgress(GuzzleTransfer $transfer): \Closure
    {
        return static fn (mixed $handle, mixed $total, mixed $bytes): int => $transfer->shouldStop($bytes) ? 1 : 0;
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
        if (\is_resource($resource)) {
            // The handler may already have closed the socket, which warns; the body's own read then fails the transfer.
            @\stream_set_timeout($resource, (int) \floor($limit), (int) (\fmod($limit, 1.0) * 1_000_000));
            $body = Utils::streamFor($resource);
        }

        return $body;
    }
}
