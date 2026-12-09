<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\BodyStream;
use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Internal\Time\SystemClock;
use Psr\Http\Message\StreamInterface;

/**
 * A PSR-7 body read in chunks, with a read failure mapped to BodyFailure.
 *
 * @internal
 */
final class PsrBody implements BodyStream
{
    private const CHUNK_BYTES = 65_536;

    /**
     * @param float $inactivityLimit seconds a read may wait for bytes before its failure counts as a timeout
     */
    public function __construct(
        private readonly StreamInterface $stream,
        private readonly float $inactivityLimit,
        private readonly Clock $clock = new SystemClock(),
    ) {}

    #[\Override]
    public function read(): ?string
    {
        $started = $this->clock->monotonic();

        try {
            if ($this->stream->eof()) {
                return null;
            }
            $chunk = $this->stream->read(self::CHUNK_BYTES);
        } catch (\Throwable $failure) {
            throw new BodyFailure(
                'The response body broke: '.$failure->getMessage(),
                Wire::looksLikeTimeout($failure, $this->clock->monotonic() - $started, $this->inactivityLimit),
                $failure,
            );
        }

        return $chunk === '' && $this->ended() ? null : $chunk;
    }

    #[\Override]
    public function close(): void
    {
        $this->stream->close();
    }

    /**
     * Whether the stream is at its end, asked again after a read that may have reached it.
     */
    private function ended(): bool
    {
        return $this->stream->eof();
    }
}
