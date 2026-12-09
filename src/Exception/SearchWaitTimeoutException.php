<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\Error\ErrorContext;
use AlsoAsked\Api\Model\Search;

/**
 * The waitTimeout or the deadline passed while the search was still running.
 *
 * The search goes on: call waitForSearch() with searchId to keep waiting, and don't perform it again.
 */
final class SearchWaitTimeoutException extends AlsoAskedException
{
    /**
     * @internal
     */
    public function __construct(
        string $message,
        ErrorContext $context,
        /** The last state of the search seen, or null when no poll returned. */
        public readonly ?Search $lastSearch,
        /** The idempotency key the search was sent with, for an error from performSearch(). */
        public readonly ?string $idempotencyKey,
    ) {
        parent::__construct($message, false, $context);
    }
}
