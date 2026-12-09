<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\Error\ErrorContext;

/**
 * No response arrived after the retries (connect failure, reset or TLS error), or a successful body was cut off.
 *
 * `getPrevious()` holds a request-free copy of the HTTP client's exception, not the exception itself, which holds the
 * request with its `X-Api-Key` header in properties and trace arguments that `print_r` and `var_dump` print. The
 * copy's message starts with the client exception's class name, as in `GuzzleHttp\Exception\ConnectException: cURL
 * error 7`, and keeps its message and code. It is dropped when this exception is serialised.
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
