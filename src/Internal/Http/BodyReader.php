<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Internal\Time\Clock;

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
    /**
     * @param float $inactivityLimit seconds a read may wait for bytes
     */
    public function __construct(private readonly Clock $clock, private readonly float $inactivityLimit) {}

    /**
     * Read a reply's whole body, or fail with the response so far when the transfer breaks.
     *
     * @throws BodyReadFailure
     */
    public function read(Reply $reply, CallBounds $bounds): Response
    {
        $empty = new Response($reply->status, $reply->headers, '', $this->clock->now());
        $encoding = $this->encoding($reply);

        try {
            $body = $this->collect($reply, $encoding, $bounds);
        } catch (BodyFailure $failure) {
            throw new BodyReadFailure($empty, $failure->timedOut, $failure);
        } finally {
            $this->close($reply);
        }
        $unsupported = $encoding !== null && $encoding !== 'gzip' && $encoding !== 'identity' ? $encoding : null;

        return new Response($reply->status, $reply->headers, $body, $this->clock->now(), $unsupported);
    }

    /**
     * The decoded body, read to its end.
     *
     * @throws BodyFailure
     */
    private function collect(Reply $reply, ?string $encoding, CallBounds $bounds): string
    {
        $gzip = new GzipBody($encoding === 'gzip');
        $received = 0;
        $parts = [];
        foreach ($this->chunks($reply, $bounds) as $chunk) {
            $received += \strlen($chunk);
            $parts[] = $gzip->feed($chunk);
        }
        $parts[] = $gzip->finish();
        $this->checkLength($reply, $encoding, $received);

        return \implode('', $parts);
    }

    /**
     * The non-empty chunks of the body, each read within the bounds and the inactivity limit.
     *
     * @return \Generator<int, string>
     *
     * @throws BodyFailure
     */
    private function chunks(Reply $reply, CallBounds $bounds): \Generator
    {
        while (true) {
            if ($bounds->expired()) {
                throw new BodyFailure("The body read passed the call's overall bound", true);
            }
            $started = $this->clock->monotonic();
            $chunk = $reply->body->read();
            $waited = $this->clock->monotonic() - $started;
            if ($chunk === null) {
                return;
            }
            if ($waited > $this->inactivityLimit) {
                throw new BodyFailure('No body bytes arrived for '.$this->inactivityLimit.' seconds', true);
            }
            if ($chunk !== '') {
                yield $chunk;
            }
        }
    }

    /**
     * Fail when a body with a known length ended short of it.
     *
     * @throws BodyFailure
     */
    private function checkLength(Reply $reply, ?string $encoding, int $received): void
    {
        if (($encoding !== null && $encoding !== 'identity') || $reply->header('Transfer-Encoding') !== null) {
            return;
        }
        $length = $reply->header('Content-Length');
        if ($length !== null && Headers::isDigits($length) && $received < (int) $length) {
            throw new BodyFailure("The body ended after {$received} of {$length} bytes");
        }
    }

    /**
     * The reply's `Content-Encoding` in lower case, or null when there is none.
     */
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
     * Close the reply's body; closing a broken stream can fail again, and the first failure is the one that counts.
     */
    private function close(Reply $reply): void
    {
        try {
            $reply->body->close();
        } catch (\Throwable) {
            // The first failure is the one that counts.
        }
    }
}
