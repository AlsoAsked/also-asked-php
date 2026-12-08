<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use Psr\Http\Message\StreamInterface;

/**
 * A PSR-7 body read in chunks, with a read failure mapped to BodyFailure.
 *
 * @internal
 */
final class PsrBody implements BodyStream
{
    private const CHUNK_BYTES = 65_536;

    public function __construct(private readonly StreamInterface $stream, private readonly float $inactivityLimit) {}

    #[\Override]
    public function read(): ?string
    {
        $started = \hrtime(true);

        try {
            if ($this->stream->eof()) {
                return null;
            }
            $chunk = $this->stream->read(self::CHUNK_BYTES);
        } catch (\Throwable $failure) {
            $waited = (\hrtime(true) - $started) / 1e9;

            throw new BodyFailure(
                'The response body broke: '.$failure->getMessage(),
                $waited >= $this->inactivityLimit * 0.9 || self::looksLikeTimeout($failure),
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

    private function ended(): bool
    {
        return $this->stream->eof();
    }

    private static function looksLikeTimeout(\Throwable $failure): bool
    {
        return \preg_match('/timed out|timeout|too slow/i', $failure->getMessage()) === 1;
    }
}
