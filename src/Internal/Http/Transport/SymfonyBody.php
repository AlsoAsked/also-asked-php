<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\BodyStream;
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

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly ResponseInterface $response,
        private readonly float $inactivityLimit,
    ) {}

    #[\Override]
    public function read(): ?string
    {
        $started = \hrtime(true);

        try {
            if ($this->chunks === null) {
                $this->chunks = $this->client->stream($this->response, $this->inactivityLimit);
                $this->chunks->rewind();
            } else {
                $this->chunks->next();
            }
            while ($this->chunks->valid()) {
                $chunk = $this->chunks->current();
                if ($chunk->isTimeout()) {
                    throw new BodyFailure("No body bytes arrived for {$this->inactivityLimit} seconds", true);
                }
                if ($chunk->isLast()) {
                    $content = $chunk->getContent();

                    return $content === '' ? null : $content;
                }
                $content = $chunk->getContent();
                if ($content !== '') {
                    return $content;
                }
                $this->chunks->next();
            }

            return null;
        } catch (TransportExceptionInterface $failure) {
            $waited = (\hrtime(true) - $started) / 1e9;

            throw new BodyFailure(
                'The response body broke: '.$failure->getMessage(),
                Wire::looksLikeTimeout($failure, $waited, $this->inactivityLimit),
                $failure,
            );
        }
    }

    #[\Override]
    public function close(): void
    {
        $this->response->cancel();
    }
}
