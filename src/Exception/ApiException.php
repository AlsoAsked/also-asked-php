<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\Error\ErrorContext;

/**
 * The API answered with an error. Subclasses name the error types; this class covers the rest.
 *
 * A response with no error type or an unknown one (for example from nginx, a load balancer or Cloudflare, or a 413 for
 * a body over 8 MB) is thrown as this class with its HTTP status.
 */
class ApiException extends AlsoAskedException
{
    /** The error type from the body's `status` field, or null when the body has none. */
    public readonly ?string $type;

    /** The HTTP status of the last response. */
    public readonly int $statusCode;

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

    /** The response's `Content-Type`, for a response without an error type. */
    public readonly ?string $contentType;

    /** The start of the body as text, for a response without an error type. */
    public readonly ?string $bodyExcerpt;

    /**
     * @internal
     */
    public function __construct(
        string $message,
        int $statusCode,
        ?string $type,
        bool $retryable,
        ErrorContext $context = new ErrorContext(),
        ?string $contentType = null,
        ?string $bodyExcerpt = null,
    ) {
        parent::__construct($message, $retryable, $context);
        $this->type = $type;
        $this->statusCode = $statusCode;
        $this->requestIds = $context->requestIds;
        $this->rayIds = $context->rayIds;
        $this->attempts = $context->attempts;
        $this->idempotencyKey = $context->idempotencyKey;
        $this->contentType = $contentType;
        $this->bodyExcerpt = $bodyExcerpt;
    }
}
