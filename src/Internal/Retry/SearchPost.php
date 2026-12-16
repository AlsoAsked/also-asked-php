<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Internal\Time\Deadline;

/**
 * The `POST /search` of a search call.
 *
 * It is the only call that creates a search, so it carries the idempotency key and asks to be sent asynchronously after
 * an attempt whose outcome is unknown.
 *
 * @internal
 */
final readonly class SearchPost extends BaseCall
{
    /**
     * The POST of a search whose facts the ledger keeps.
     *
     * @param array<string, mixed> $body the request body, without `async`
     * @param null|Deadline $conflictBound the budget for waiting out another request that holds the key, or null for
     *                                     none
     */
    public function __construct(
        Limits $limits,
        CallBounds $bounds,
        private array $body,
        private SearchLedger $ledger,
        private ?Deadline $conflictBound,
    ) {
        parent::__construct('POST', '/search', '/search', $limits, $bounds);
    }

    #[\Override]
    public function idempotencyKey(): ?string
    {
        return $this->ledger->idempotencyKey();
    }

    #[\Override]
    public function search(): SearchLedger
    {
        return $this->ledger;
    }

    #[\Override]
    public function createsSearch(): bool
    {
        return true;
    }

    #[\Override]
    public function conflictBound(): ?Deadline
    {
        return $this->conflictBound;
    }

    #[\Override]
    public function payload(float $timeout, AttemptLog $log): array
    {
        $async = $log->sendsAsync() || $this->mustBeAsync($timeout);
        if ($async && $this->limits()->timeoutIsDefault) {
            $timeout = \min($timeout, Defaults::REQUEST_TIMEOUT_OTHER);
        }
        $headers = ['Content-Type' => 'application/json'];
        $key = $this->ledger->idempotencyKey();
        if ($key !== null) {
            $headers['Idempotency-Key'] = $key;
        }
        $json = \json_encode(
            [...$this->body, 'async' => $async],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
        );

        return ['json' => $json, 'headers' => $headers, 'timeout' => $timeout];
    }

    /**
     * Whether an attempt must ask for the search asynchronously.
     *
     * The API answers a synchronous POST within its own wait and a margin, so an attempt, the wait timeout or the
     * deadline that leaves less than that can't hold it.
     */
    private function mustBeAsync(float $timeout): bool
    {
        $least = \min($timeout, $this->bounds()->remaining() ?? INF);

        return $least < Defaults::SERVER_SYNCHRONOUS_WAIT + Defaults::ASYNC_FIRST_MARGIN;
    }
}
