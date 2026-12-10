<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * A webhook body was larger than its cap: answer it with 413 and log it.
 *
 * Webhooks::verify() takes the body as a string, so the SDK never throws this; it is here for a handler that caps the
 * body it reads and wants one exception type for it.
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
