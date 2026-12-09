<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

/**
 * A body read chunk by chunk. read() returns null at the end and throws BodyFailure when the transfer breaks.
 *
 * @internal
 */
interface BodyStream
{
    /**
     * The next chunk of the body, or null at its end.
     *
     * @throws BodyFailure
     */
    public function read(): ?string;

    /**
     * Release the transfer, whether or not the body was read to its end.
     */
    public function close(): void;
}
