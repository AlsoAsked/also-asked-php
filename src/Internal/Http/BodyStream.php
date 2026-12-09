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
     * @throws BodyFailure
     */
    public function read(): ?string;

    public function close(): void;
}
