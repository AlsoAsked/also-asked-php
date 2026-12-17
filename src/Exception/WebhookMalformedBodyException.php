<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The webhook body passed verification but is empty, not a JSON object, doesn't decode, or was created through API v1.
 *
 * Answer 2xx and log it, because a retry sends the same body.
 */
final class WebhookMalformedBodyException extends AlsoAskedException
{
    /**
     * @internal
     */
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, false, previous: $previous);
    }
}
