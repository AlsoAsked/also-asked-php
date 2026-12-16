<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

/**
 * Decodes a gzip body chunk by chunk, when the body really is gzip.
 *
 * Under `Content-Encoding: gzip` the first two bytes say whether the body is still gzip or a client already decoded
 * it: they are held until both are in, and a body that starts with 1f 8b is inflated. Concatenated gzip members
 * decode as one stream, and trailing bytes after a complete member are ignored.
 *
 * @internal
 */
final class GzipBody
{
    private string $buffer = '';

    private ?\InflateContext $inflater = null;

    private bool $completed = false;

    private bool $trailing = false;

    private bool $final = false;

    /**
     * @param bool $gzip whether the response says `Content-Encoding: gzip`; any other body passes through as it is
     */
    public function __construct(private bool $gzip) {}

    /**
     * The decoded bytes of the next chunk, which are none while the first two bytes are still being held.
     *
     * @throws BodyFailure
     */
    public function feed(string $chunk): string
    {
        if (!$this->gzip) {
            return $chunk;
        }
        if ($this->trailing) {
            return '';
        }
        $this->buffer .= $chunk;

        return $this->drain();
    }

    /**
     * The bytes left when the body ends: a held first byte, and the end of a gzip stream.
     *
     * @throws BodyFailure when the gzip stream ended before its end-of-stream marker
     */
    public function finish(): string
    {
        if (!$this->gzip) {
            return '';
        }
        if ($this->trailing) {
            $this->buffer = '';

            return '';
        }
        $this->final = true;

        return $this->drain();
    }

    /**
     * Decode the buffered bytes, starting another gzip member after a complete one and ignoring trailing bytes.
     *
     * @throws BodyFailure
     */
    private function drain(): string
    {
        $out = '';
        while (($piece = $this->drainStep()) !== null) {
            $out .= $piece;
        }

        return $out;
    }

    /**
     * One step of decoding: start a member, inflate its bytes or stop for more data.
     *
     * @throws BodyFailure
     */
    private function drainStep(): ?string
    {
        if ($this->trailing) {
            $this->buffer = '';

            return null;
        }
        if (!$this->gzip) {
            return $this->takeBuffer();
        }
        if ($this->inflater === null) {
            return $this->beginOrHold();
        }
        if ($this->buffer === '' && !$this->final) {
            return null;
        }

        return $this->inflateStep();
    }

    /**
     * Start the next member, hold an incomplete header or pass a body that isn't gzip through.
     *
     * @throws BodyFailure
     */
    private function beginOrHold(): ?string
    {
        if ($this->buffer === '') {
            return null;
        }
        if (\strlen($this->buffer) < 2) {
            if (!$this->final) {
                return null;
            }
            if ($this->completed) {
                $this->buffer = '';

                return null;
            }
            $this->gzip = false;

            return $this->takeBuffer();
        }
        if (!\str_starts_with($this->buffer, "\x1f\x8b")) {
            if ($this->completed) {
                $this->trailing = true;
                $this->buffer = '';

                return null;
            }
            $this->gzip = false;

            return $this->takeBuffer();
        }
        $this->inflater = self::newInflater();

        return '';
    }

    /**
     * Feed the buffer to the current gzip member and keep whatever comes after its end.
     *
     * @throws BodyFailure
     */
    private function inflateStep(): string
    {
        $inflater = $this->inflater;
        \assert($inflater !== null);
        $before = \inflate_get_read_len($inflater);
        // Corrupt data makes inflate_add warn as well as return false; the failure is the one that counts.
        $decoded = @\inflate_add($inflater, $this->buffer, $this->final ? ZLIB_FINISH : ZLIB_NO_FLUSH);
        if ($decoded === false) {
            $message = $this->final
                ? 'The gzip stream ended before its end-of-stream marker'
                : 'The gzip body is corrupt';

            throw new BodyFailure($message);
        }
        $consumed = \inflate_get_read_len($inflater) - $before;
        if ($consumed > 0) {
            $this->buffer = \substr($this->buffer, $consumed);
        }
        if (self::finished($inflater)) {
            $this->inflater = null;
            $this->completed = true;

            return $decoded;
        }
        if ($this->final) {
            throw new BodyFailure('The gzip stream ended before its end-of-stream marker');
        }
        if ($this->buffer !== '' && $consumed === 0) {
            throw new BodyFailure('The gzip body is corrupt');
        }

        return $decoded;
    }

    /**
     * Take the buffered bytes, or null when there are none.
     */
    private function takeBuffer(): ?string
    {
        if ($this->buffer === '') {
            return null;
        }
        $out = $this->buffer;
        $this->buffer = '';

        return $out;
    }

    /**
     * Whether the stream has seen its end-of-stream marker, asked again after each chunk.
     *
     * @phpstan-impure
     */
    private static function finished(\InflateContext $inflater): bool
    {
        return \inflate_get_status($inflater) === ZLIB_STREAM_END;
    }

    /**
     * A new zlib context for a gzip stream.
     *
     * @throws BodyFailure
     */
    private static function newInflater(): \InflateContext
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
}
