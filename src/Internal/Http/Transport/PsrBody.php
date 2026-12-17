<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\BodyStream;
use Psr\Http\Message\StreamInterface;

/**
 * A PSR-7 body read in chunks, with a read failure mapped to BodyFailure.
 *
 * @internal
 */
final class PsrBody implements BodyStream
{
    private const CHUNK_BYTES = 65_536;

    public function __construct(
        private readonly StreamInterface $stream,
    ) {}

    #[\Override]
    public function read(): ?string
    {
        try {
            if ($this->stream->eof()) {
                return null;
            }
            // A stack decoder (Guzzle 7's zlib filter, for example) can emit a notice while reporting a
            // corrupt body; the failed read below maps that to BodyFailure, so the notice isn't useful here.
            $chunk = @$this->stream->read(self::CHUNK_BYTES);

            return $chunk === '' && $this->ended() ? null : $chunk;
        } catch (\Throwable $failure) {
            throw new BodyFailure('The response body broke: '.$failure->getMessage(), Wire::isTimeout($failure), $failure);
        }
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
