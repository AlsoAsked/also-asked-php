<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\Error\ErrorContext;

/**
 * The search was deleted while performSearch() or waitForSearch() waited for it.
 */
final class SearchDeletedException extends AlsoAskedException
{
    /**
     * @internal
     */
    public function __construct(
        string $message,
        ErrorContext $context,
        /** The idempotency key the search was sent with, for an error from performSearch(). */
        public readonly ?string $idempotencyKey,
    ) {
        parent::__construct($message, false, $context);
    }
}
