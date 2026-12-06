<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * A call argument failed a local check, so nothing was sent.
 */
final class InvalidArgumentException extends AlsoAskedException
{
    /**
     * @internal
     */
    public function __construct(
        string $message,
        /** The argument that failed, by its name in this SDK (for example `coordinates`). */
        public readonly string $argument,
    ) {
        parent::__construct($message, false);
    }
}
