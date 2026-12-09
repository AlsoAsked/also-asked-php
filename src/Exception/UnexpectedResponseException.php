<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\Error\ErrorContext;

/**
 * A redirect, or a complete successful body that isn't JSON or doesn't decode.
 *
 * The SDK never follows redirects; location names the target.
 */
final class UnexpectedResponseException extends AlsoAskedException
{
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

    /** The response's `Content-Type`. */
    public readonly ?string $contentType;

    /** The start of the body as text. */
    public readonly ?string $bodyExcerpt;

    /** The `Location` header of a redirect. */
    public readonly ?string $location;

    /**
     * @internal
     */
    public function __construct(
        string $message,
        int $statusCode,
        ErrorContext $context,
        ?string $contentType = null,
        ?string $bodyExcerpt = null,
        ?string $location = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, false, $context, $previous);
        $this->statusCode = $statusCode;
        $this->requestIds = $context->requestIds;
        $this->rayIds = $context->rayIds;
        $this->attempts = $context->attempts;
        $this->idempotencyKey = $context->idempotencyKey;
        $this->contentType = $contentType;
        $this->bodyExcerpt = $bodyExcerpt;
        $this->location = $location;
    }
}
