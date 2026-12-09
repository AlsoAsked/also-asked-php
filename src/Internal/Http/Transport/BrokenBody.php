<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\BodyStream;

/**
 * The body of a response whose transfer broke after its headers arrived: it fails at once with the transport's error.
 *
 * @internal
 */
final class BrokenBody implements BodyStream
{
    /**
     * @param bool $timedOut whether the transfer's failure was a timeout, which the body's failure reports
     */
    public function __construct(private readonly \Throwable $failure, private readonly bool $timedOut) {}

    #[\Override]
    public function read(): ?string
    {
        throw new BodyFailure(
            'The response body broke: '.$this->failure->getMessage(),
            $this->timedOut,
            $this->failure,
        );
    }

    #[\Override]
    public function close(): void {}
}
