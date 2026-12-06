<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\ErrorContext;
use AlsoAsked\Api\Internal\Stub;
use AlsoAsked\Api\Model\RateLimit;

/**
 * The base of every exception the SDK throws.
 *
 * The fields hold what the last response of the call said; each is null when that response didn't carry it. Messages
 * and the serialised form never contain the API key or the webhook signing key.
 */
abstract class AlsoAskedException extends \Exception
{
    /** Whether sending this exact call again is safe. */
    public readonly bool $retryable;

    /** The last `X-Request-Id` that had a value, to give support. */
    public readonly ?string $requestId;

    /** The last `CF-Ray` header, or the Ray ID of a Cloudflare error body. */
    public readonly ?string $rayId;

    /** The account's spendable credits from the last response's `X-AlsoAsked-Credits`. */
    public readonly ?int $credits;

    /** The rate limit from the last response's `X-RateLimit-*` headers. */
    public readonly ?RateLimit $rateLimit;

    /** The last response's `Retry-After`, in seconds from when it arrived. */
    public readonly float|int|null $retryAfter;

    /** The ID of the search the call was waiting on, when it was known. */
    public readonly ?string $searchId;

    /**
     * @internal
     */
    public function __construct(
        string $message,
        bool $retryable,
        ErrorContext $context = new ErrorContext(),
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
        $this->retryable = $retryable;
        $this->requestId = $context->requestId;
        $this->rayId = $context->rayId;
        $this->credits = $context->credits;
        $this->rateLimit = $context->rateLimit;
        $this->retryAfter = $context->retryAfter;
        $this->searchId = $context->searchId;
    }

    /**
     * Keep only the message, code, file and line when serialised, so the transport cause and the trace stay out.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        Stub::notImplemented();
    }

    /**
     * Restore the message, code, file and line kept by __serialize().
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        Stub::notImplemented();
    }
}
