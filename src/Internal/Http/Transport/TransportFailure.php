<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

/**
 * No response arrived: a connect failure, a reset, a TLS error or a timeout before the headers.
 *
 * @internal
 */
final class TransportFailure extends \RuntimeException
{
    /**
     * A failure to get a response, with its reason and cause.
     *
     * @param bool $timedOut whether the failure was a timeout
     */
    public function __construct(string $message, public readonly bool $timedOut = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
