<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Internal\Time\Deadline;

/**
 * Reads a reply's body under the inactivity limit and the call's bounds, and decodes gzip.
 *
 * It decodes only when the response says `Content-Encoding: gzip` and the bytes start with 1f 8b, which also covers
 * clients that already decoded the body. Any other content encoding is left as received and reported.
 *
 * @internal
 */
final class BodyReader
{
    public function __construct(private readonly Clock $clock, private readonly float $inactivityLimit) {}

    /**
     * @param array<null|Deadline> $bounds
     *
     * @throws BodyReadFailure
     */
    public function read(Reply $reply, array $bounds): Response
    {
        $empty = new Response($reply->status, $reply->headers, '', $this->clock->now());
        $encoding = $this->encoding($reply);
        $unsupported = $encoding !== null && $encoding !== 'gzip' && $encoding !== 'identity' ? $encoding : null;
        $inflater = null;
        $chunks = [];
        $received = 0;
        // Under `Content-Encoding: gzip`, the first two bytes say whether the body is still gzip or a client already
        // decoded it; they are held until both are in.
        $deciding = $encoding === 'gzip';
        $held = '';

        try {
            while (true) {
                $this->checkBounds($bounds);
                $started = $this->clock->monotonic();
                $chunk = $reply->body->read();
                $waited = $this->clock->monotonic() - $started;
                if ($chunk === null) {
                    break;
                }
                if ($waited > $this->inactivityLimit) {
                    throw new BodyFailure('No body bytes arrived for '.$this->inactivityLimit.' seconds', true);
                }
                if ($chunk === '') {
                    continue;
                }
                $received += \strlen($chunk);
                if ($deciding) {
                    $chunk = $held.$chunk;
                    if (\strlen($chunk) < 2) {
                        $held = $chunk;

                        continue;
                    }
                    $held = '';
                    $deciding = false;
                    if (\str_starts_with($chunk, "\x1f\x8b")) {
                        $inflater = $this->inflater();
                    }
                }
                if ($inflater !== null) {
                    $decoded = @\inflate_add($inflater, $chunk, ZLIB_NO_FLUSH);
                    if ($decoded === false) {
                        throw new BodyFailure('The gzip body is corrupt');
                    }
                    $chunks[] = $decoded;
                } else {
                    $chunks[] = $chunk;
                }
            }
            if ($held !== '') {
                $chunks[] = $held;
            }
            if (($encoding === null || $encoding === 'identity') && $reply->header('Transfer-Encoding') === null) {
                $length = $reply->header('Content-Length');
                if ($length !== null && \preg_match('/^[0-9]+$/D', $length) === 1 && $received < (int) $length) {
                    throw new BodyFailure("The body ended after {$received} of {$length} bytes");
                }
            }
            if ($inflater !== null && !self::finished($inflater)) {
                $tail = @\inflate_add($inflater, '', ZLIB_FINISH);
                if ($tail === false || !self::finished($inflater)) {
                    throw new BodyFailure('The gzip stream ended before its end-of-stream marker');
                }
                $chunks[] = $tail;
            }
        } catch (BodyFailure $failure) {
            throw new BodyReadFailure($empty, $failure->timedOut, $failure);
        } finally {
            $this->close($reply);
        }

        return new Response(
            $reply->status,
            $reply->headers,
            \implode('', $chunks),
            $this->clock->now(),
            $unsupported,
        );
    }

    /**
     * @param array<null|Deadline> $bounds
     *
     * @throws BodyFailure
     */
    private function checkBounds(array $bounds): void
    {
        foreach ($bounds as $bound) {
            if ($bound?->expired() === true) {
                throw new BodyFailure("The body read passed the call's overall bound", true);
            }
        }
    }

    private function encoding(Reply $reply): ?string
    {
        $value = $reply->header('Content-Encoding');
        if ($value === null) {
            return null;
        }
        $value = \strtolower(\trim($value));

        return $value === '' ? null : $value;
    }

    /**
     * @phpstan-impure
     */
    private static function finished(\InflateContext $inflater): bool
    {
        return \inflate_get_status($inflater) === ZLIB_STREAM_END;
    }

    private function inflater(): \InflateContext
    {
        $context = \function_exists('inflate_init') ? \inflate_init(ZLIB_ENCODING_GZIP) : false;
        if ($context === false) {
            // @codeCoverageIgnoreStart
            // Only a PHP built without ext-zlib gets here, and every CI image has it.
            throw new BodyFailure('This PHP has no zlib support to decode a gzip body');
            // @codeCoverageIgnoreEnd
        }

        return $context;
    }

    private function close(Reply $reply): void
    {
        try {
            $reply->body->close();
        } catch (\Throwable) {
            // Closing a broken stream can fail again; the first failure is the one that counts.
        }
    }
}
