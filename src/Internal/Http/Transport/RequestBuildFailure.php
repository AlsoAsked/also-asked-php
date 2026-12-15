<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

/**
 * A PSR-17 factory failed to build a request, before anything was sent.
 *
 * It carries the original failure's class, message and code, never the exception itself, whose trace holds the request
 * with its API key.
 *
 * @internal
 */
final class RequestBuildFailure extends \RuntimeException
{
    /**
     * A build failure with the original failure's class, message and code.
     */
    public function __construct(
        public readonly string $causeClass,
        public readonly string $causeMessage,
        public readonly int $causeCode,
    ) {
        parent::__construct('The request could not be built: '.$causeMessage);
    }
}
