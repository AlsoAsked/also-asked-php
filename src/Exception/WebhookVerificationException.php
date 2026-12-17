<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Enum\WebhookVerificationReason;

/**
 * The webhook request failed verification or is too old: answer it with 401.
 */
final class WebhookVerificationException extends AlsoAskedException
{
    /**
     * @internal
     */
    public function __construct(
        string $message,
        /** Why the request was rejected. */
        public readonly WebhookVerificationReason $reason,
    ) {
        parent::__construct($message, false);
    }
}
