<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * A webhook body was larger than its cap: answer it with 413 and log it.
 */
final class WebhookBodyTooLargeException extends AlsoAskedException
{
    /**
     * @internal
     */
    public function __construct(
        string $message,
        /** The cap that was exceeded, in bytes. */
        public readonly int $maxBodyBytes,
    ) {
        parent::__construct($message, false);
    }
}
