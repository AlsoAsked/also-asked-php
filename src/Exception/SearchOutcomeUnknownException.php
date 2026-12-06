<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\ErrorContext;
use AlsoAsked\Api\SearchOptions;

/**
 * POST /search ended without a usable response, so the search may have been created and charged.
 *
 * Don't call performSearch() again with a new key, which can charge a second search. Resend with the same terms in the
 * same order, the same options and this exception's idempotencyKey before retryBefore to get the search without
 * paying twice.
 */
final class SearchOutcomeUnknownException extends AlsoAskedException
{
    /** The idempotency key every attempt sent; resend with it. */
    public readonly string $idempotencyKey;

    /**
     * The terms and options as sent, never headers.
     *
     * @var array{terms: list<string>, options: null|SearchOptions}
     */
    public readonly array $searchInputs;

    /** When the first attempt was sent. */
    public readonly \DateTimeImmutable $firstSentAt;

    /** The end of the 24 hours from the first attempt in which a resend with the key returns the search. */
    public readonly \DateTimeImmutable $retryBefore;

    /** The number of attempts sent. */
    public readonly int $attempts;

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

    /**
     * @internal
     *
     * @param array{terms: list<string>, options: null|SearchOptions} $searchInputs
     */
    public function __construct(
        string $message,
        string $idempotencyKey,
        array $searchInputs,
        \DateTimeImmutable $firstSentAt,
        ErrorContext $context,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, false, $context, $previous);
        $this->idempotencyKey = $idempotencyKey;
        $this->searchInputs = $searchInputs;
        $this->firstSentAt = $firstSentAt;
        $this->retryBefore = $firstSentAt->add(new \DateInterval('PT24H'));
        $this->attempts = $context->attempts;
        $this->requestIds = $context->requestIds;
        $this->rayIds = $context->rayIds;
    }
}
