<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

/**
 * Decodes a gzip body chunk by chunk, when the body really is gzip.
 *
 * Under `Content-Encoding: gzip` the first two bytes say whether the body is still gzip or a client already decoded
 * it: they are held until both are in, and a body that starts with 1f 8b is inflated.
 *
 * @internal
 */
final class GzipBody
{
    private string $held = '';

    private ?\InflateContext $inflater = null;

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
        if ($this->gzip) {
            $chunk = $this->held.$chunk;
            if (\strlen($chunk) < 2) {
                $this->held = $chunk;

                return '';
            }
            $this->held = '';
            $this->gzip = false;
            if (\str_starts_with($chunk, "\x1f\x8b")) {
                $this->inflater = self::newInflater();
            }
        }

        return $this->inflater === null ? $chunk : $this->inflate($this->inflater, $chunk);
    }

    /**
     * The bytes left when the body ends: a held first byte, and the end of a gzip stream.
     *
     * @throws BodyFailure when the gzip stream ended before its end-of-stream marker
     */
    public function finish(): string
    {
        if ($this->inflater === null || self::finished($this->inflater)) {
            return $this->held;
        }
        // Corrupt data makes inflate_add warn as well as return false; the failure is the one that counts.
        $tail = @\inflate_add($this->inflater, '', ZLIB_FINISH);
        if ($tail === false || !self::finished($this->inflater)) {
            throw new BodyFailure('The gzip stream ended before its end-of-stream marker');
        }

        // @codeCoverageIgnoreStart
        // Only a zlib that finishes a stream it hasn't ended gets here, and none known does.
        return $this->held.$tail;
        // @codeCoverageIgnoreEnd
    }

    /**
     * The decoded bytes of a chunk of a started gzip stream.
     *
     * @throws BodyFailure
     */
    private function inflate(\InflateContext $inflater, string $chunk): string
    {
        // Corrupt data makes inflate_add warn as well as return false; the failure is the one that counts.
        $decoded = @\inflate_add($inflater, $chunk, ZLIB_NO_FLUSH);
        if ($decoded === false) {
            throw new BodyFailure('The gzip body is corrupt');
        }

        return $decoded;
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
