<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Internal\Time\SystemClock;

/**
 * Reads a reply's body under the inactivity limit and the call's bounds.
 *
 * The HTTP stack negotiates and decodes response compression; a body that still carries a Content-Encoding is
 * reported for the response to reject.
 *
 * @internal
 */
final class BodyReader
{
    private readonly Clock $timer;

    /**
     * @param float $inactivityLimit seconds a read may wait for bytes
     * @param null|Clock $timer the monotonic clock for read gaps; the wall clock seam by default
     */
    public function __construct(
        private readonly Clock $clock,
        private readonly float $inactivityLimit,
        ?Clock $timer = null,
    ) {
        $this->timer = $timer ?? new SystemClock();
    }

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
            $body = $this->collect($reply, $bounds);
            $this->checkDecoded($reply, $body);
        } catch (BodyFailure $failure) {
            if ($reply->status >= 200 && $reply->status < 300 && $encoding !== null) {
                return new Response($reply->status, $reply->headers, '', $this->clock->now(), $encoding);
            }

            throw new BodyReadFailure($empty, $failure->timedOut, $failure);
        } finally {
            $this->close($reply);
        }
        $unsupported = $body === '' ? null : $this->encoding($reply);

        return new Response($reply->status, $reply->headers, $body, $this->clock->now(), $unsupported);
    }

    /**
     * The body bytes, read to the end.
     *
     * @throws BodyFailure
     */
    private function collect(Reply $reply, CallBounds $bounds): string
    {
        $received = 0;
        $parts = [];
        foreach ($this->chunks($reply, $bounds) as $chunk) {
            $received += \strlen($chunk);
            $parts[] = $chunk;
        }
        $this->checkLength($reply, $received);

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
            $started = $this->timer->monotonic();

            try {
                $chunk = $reply->body->read();
            } catch (BodyFailure $failure) {
                if (!$failure->timedOut && $this->timer->monotonic() - $started > $this->inactivityLimit) {
                    throw new BodyFailure(
                        'No body bytes arrived for '.$this->inactivityLimit.' seconds',
                        true,
                        $failure,
                    );
                }

                throw $failure;
            }
            $waited = $this->timer->monotonic() - $started;
            if ($waited > $this->inactivityLimit) {
                throw new BodyFailure('No body bytes arrived for '.$this->inactivityLimit.' seconds', true);
            }
            if ($chunk === null) {
                return;
            }
            if ($chunk !== '') {
                yield $chunk;
            }
        }
    }

    /**
     * Fail when a compressed 2xx body the stack decoded is not complete JSON: Guzzle and Symfony stop reading a
     * truncated gzip stream without reporting it, leaving a partial body.
     *
     * @throws BodyFailure
     */
    private function checkDecoded(Reply $reply, string $body): void
    {
        if ($body === '' || $reply->status < 200 || $reply->status >= 300 || $reply->header('x-encoded-content-encoding') === null) {
            return;
        }

        try {
            \json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $failure) {
            throw new BodyFailure('The compressed response body did not decode completely', false, $failure);
        }
    }

    /**
     * Fail when a body with a known length ended short of it.
     *
     * @throws BodyFailure
     */
    private function checkLength(Reply $reply, int $received): void
    {
        if ($reply->header('Content-Encoding') !== null || $reply->header('Transfer-Encoding') !== null) {
            return;
        }
        $length = $reply->header('Content-Length');
        if ($length !== null && Headers::isDigits($length) && $received < (int) $length) {
            throw new BodyFailure("The body ended after {$received} of {$length} bytes");
        }
    }

    /**
     * The reply's `Content-Encoding`, trimmed, or null when it is absent or empty.
     */
    private function encoding(Reply $reply): ?string
    {
        $value = $reply->header('Content-Encoding');
        if ($value === null) {
            return null;
        }
        $value = \trim($value);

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
