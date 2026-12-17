<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Internal\Time\SystemClock;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Sends through a Guzzle client with no redirects, no HTTP errors and its native timeout options per request.
 *
 * `requestTimeout` maps to Guzzle's total `timeout` and its `connect_timeout`. The body inactivity limit applies only
 * after the response headers: Guzzle 8 keeps its `read_timeout` and progress callback, while Guzzle 7's curl handler
 * gets a raw curl progress callback that is armed by `on_headers`. Guzzle 8's stream handler is the one stack whose
 * `read_timeout` would also cover the header wait, so it starts that timer at the request timeout and arms the body
 * stream itself in `on_headers`.
 *
 * @internal
 */
final class GuzzleTransport implements Transport
{
    private readonly int $major;

    private readonly Clock $clock;

    /**
     * A transport over a Guzzle client.
     *
     * @param null|int $major the Guzzle major version, or null to ask the installed client interface
     * @param null|Clock $clock the clock of the post-headers progress bound, or null for the system clock
     */
    public function __construct(
        private readonly ClientInterface $client,
        ?int $major = null,
        ?Clock $clock = null,
    ) {
        $this->major = $major ?? (\defined(ClientInterface::class.'::MAJOR_VERSION')
            ? (int) \constant(ClientInterface::class.'::MAJOR_VERSION')
            : 7);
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
        $captured = null;
        $timedOut = false;
        $lastDownload = -1;
        $lastAt = null;
        $limit = $request->bodyInactivityLimit;
        $clock = $this->clock;
        $streamHandler = $this->major >= 8 && $this->usesStreamHandler();
        $options = [
            'allow_redirects' => false,
            'http_errors' => false,
            'stream' => true,
            'decode_content' => 'gzip',
            'connect_timeout' => $request->requestTimeout,
            'timeout' => $request->requestTimeout,
            'read_timeout' => $streamHandler ? $request->requestTimeout : $limit,
            'on_headers' => static function (ResponseInterface $response) use (&$captured, &$lastDownload, &$lastAt, $clock, $streamHandler, $limit): void {
                $captured = $response;
                $lastDownload = 0;
                $lastAt = $clock->monotonic();
                if ($streamHandler) {
                    self::limitBodyStream($response->getBody(), $limit);
                }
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
            if ($lastAt !== null && $now - $lastAt >= $limit) {
                $timedOut = true;

                return 1;
            }

            return 0;
        };
        if ($this->major >= 8) {
            $options['progress'] = $bound;
        } elseif (\defined('CURLOPT_NOPROGRESS') && \defined('CURLOPT_PROGRESSFUNCTION')) {
            $curlBound = static fn (mixed $resource, mixed $downloadSize, mixed $downloaded, mixed $uploadSize, mixed $uploaded): int => $bound($downloadSize, $downloaded, $uploadSize, $uploaded);
            $options['curl'] = [
                \constant('CURLOPT_NOPROGRESS') => false,
                \constant('CURLOPT_PROGRESSFUNCTION') => $curlBound,
            ];
        }

        try {
            $response = $this->client->send(
                new GuzzleRequest($request->method, $request->url, $request->headers, $request->body),
                $options,
            );
        } catch (\Exception|GuzzleException $failure) {
            $isTimeout = $timedOut || Wire::isTimeout($failure);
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
     * Whether the injected Guzzle client's underlying handler is the stream handler.
     */
    private function usesStreamHandler(): bool
    {
        if (!$this->client instanceof Client) {
            return false;
        }
        $handler = $this->client->getConfig('handler');
        if ($handler instanceof HandlerStack) {
            try {
                $handler = (new \ReflectionProperty($handler, 'handler'))->getValue($handler);
            } catch (\ReflectionException) {
                return false;
            }
        }

        return $handler instanceof StreamHandler;
    }

    /**
     * Arm the HTTP resource under a Guzzle 8 stream handler response body with the body inactivity limit.
     */
    private static function limitBodyStream(StreamInterface $stream, float $limit): void
    {
        $seen = [];
        $resource = self::findHttpResource($stream, $seen);
        if ($resource === null) {
            return;
        }
        $seconds = (int) \floor($limit);
        \stream_set_timeout($resource, $seconds, (int) \round(($limit - $seconds) * 1_000_000));
    }

    /**
     * The HTTP transport resource inside a Guzzle response body's stream chain, or null when there is none.
     *
     * @param array<int, true> $seen the objects visited so far
     *
     * @return null|resource
     */
    private static function findHttpResource(object $stream, array &$seen, int $depth = 0): mixed
    {
        $id = \spl_object_id($stream);
        if ($depth > 10 || isset($seen[$id])) {
            return null;
        }
        $seen[$id] = true;
        foreach ((new \ReflectionObject($stream))->getProperties() as $property) {
            if (!$property->isInitialized($stream)) {
                continue;
            }
            $value = $property->getValue($stream);
            if (\is_resource($value)) {
                $metadata = \stream_get_meta_data($value);
                if ($metadata['wrapper_type'] === 'http') {
                    return $value;
                }
            } elseif (\is_object($value)) {
                $found = self::findHttpResource($value, $seen, $depth + 1);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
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
