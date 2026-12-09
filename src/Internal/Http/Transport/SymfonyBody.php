<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\BodyStream;
use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Internal\Time\SystemClock;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * A Symfony response body read through its chunk stream, with the inactivity limit as the stream timeout.
 *
 * @internal
 */
final class SymfonyBody implements BodyStream
{
    /** @var null|\Iterator<ResponseInterface, ChunkInterface> */
    private ?\Iterator $chunks = null;

    /**
     * @param float $inactivityLimit seconds the stream may wait for a chunk before it counts as a timeout
     */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly ResponseInterface $response,
        private readonly float $inactivityLimit,
        private readonly Clock $clock = new SystemClock(),
    ) {}

    #[\Override]
    public function read(): ?string
    {
        $started = $this->clock->monotonic();

        try {
            $this->advance();

            return $this->nextContent();
        } catch (TransportExceptionInterface $failure) {
            throw new BodyFailure(
                'The response body broke: '.$failure->getMessage(),
                Wire::looksLikeTimeout($failure, $this->clock->monotonic() - $started, $this->inactivityLimit),
                $failure,
            );
        }
    }

    #[\Override]
    public function close(): void
    {
        $this->response->cancel();
    }

    /**
     * Start the chunk stream on the first read, and step it on every later one.
     */
    private function advance(): void
    {
        if ($this->chunks === null) {
            $this->chunks = $this->client->stream($this->response, $this->inactivityLimit);
            $this->chunks->rewind();

            return;
        }
        $this->chunks->next();
    }

    /**
     * The content of the next chunk that has any, or null at the end of the stream.
     *
     * @throws BodyFailure
     * @throws TransportExceptionInterface
     */
    private function nextContent(): ?string
    {
        $chunks = $this->chunks;
        while ($chunks?->valid() === true) {
            $chunk = $chunks->current();
            if ($chunk->isTimeout()) {
                throw new BodyFailure("No body bytes arrived for {$this->inactivityLimit} seconds", true);
            }
            $content = $chunk->getContent();
            if ($chunk->isLast()) {
                return $content === '' ? null : $content;
            }
            if ($content !== '') {
                return $content;
            }
            $chunks->next();
        }

        return null;
    }
}
