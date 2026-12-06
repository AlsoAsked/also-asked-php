<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\ErrorContext;

/**
 * No response arrived after the retries (connect failure, reset or TLS error), or a successful body was cut off.
 *
 * getPrevious() holds the HTTP client's exception. It is dropped when this exception is serialised.
 */
class ApiConnectionException extends AlsoAskedException
{
    /**
     * Every request ID seen, in order.
     *
     * @var list<string>
     */
    public readonly array $requestIds;

    /**
     * Every Ray ID seen, in order.
     *
     * @var list<string>
     */
    public readonly array $rayIds;

    /** The number of attempts sent. */
    public readonly int $attempts;

    /** The idempotency key the call sent, for errors from performSearch(), startSearch() and waitForSearch(). */
    public readonly ?string $idempotencyKey;

    /**
     * @internal
     */
    public function __construct(string $message, ErrorContext $context, ?\Throwable $previous = null)
    {
        parent::__construct($message, true, $context, $previous);
        $this->requestIds = $context->requestIds;
        $this->rayIds = $context->rayIds;
        $this->attempts = $context->attempts;
        $this->idempotencyKey = $context->idempotencyKey;
    }
}
