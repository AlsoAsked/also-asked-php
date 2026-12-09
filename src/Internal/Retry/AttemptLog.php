<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Error\CallFacts;
use AlsoAsked\Api\Internal\Error\RequestIdentity;
use AlsoAsked\Api\Internal\Error\UnknownOutcome;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Model\ResponseMeta;

/**
 * What the attempts of one call have produced so far: their count, the retry budgets spent and the IDs seen.
 *
 * Only `Requester::execute()` creates and changes one. The error factory reads a snapshot of it, CallFacts.
 *
 * @internal
 */
final class AttemptLog
{
    private int $attempts = 0;

    private int $retries = 0;

    private int $conflicts = 0;

    private bool $lastFailureRetryable = false;

    private ?float $lastAttemptAt = null;

    private ?float $lastResponseAt = null;

    private bool $ambiguous;

    private bool $conflictBudgetExhausted;

    private ?ResponseMeta $lastMeta;

    private bool $asyncRetry = false;

    /** @var list<string> */
    private array $requestIds = [];

    /** @var list<string> */
    private array $rayIds = [];

    /**
     * A log of no attempts yet, for a call.
     *
     * @param float $startedAt the clock's time when the call began, which stands for the last attempt until one is sent
     */
    public function __construct(private readonly Call $call, private readonly float $startedAt)
    {
        $this->ambiguous = $call->search()->ambiguous ?? false;
        $this->conflictBudgetExhausted = $call->search()->conflictBudgetExhausted ?? false;
        $this->lastMeta = $call->search()?->lastMeta;
    }

    /**
     * The call the attempts are for.
     */
    public function call(): Call
    {
        return $this->call;
    }

    /**
     * How many attempts have begun.
     */
    public function attempts(): int
    {
        return $this->attempts;
    }

    /**
     * Count an attempt that is about to be sent.
     */
    public function beginAttempt(): void
    {
        ++$this->attempts;
    }

    /**
     * Keep what an attempt sent and received: its times and the IDs of its response.
     */
    public function recordSent(Sent $sent): void
    {
        $this->lastAttemptAt = $sent->sentAt;
        $response = $sent->response;
        if ($response === null) {
            return;
        }
        $this->recordIds($response);
        $this->lastResponseAt = $response->arrivedAt;
    }

    /**
     * The numbers the next retry and the next conflict wait would have.
     */
    public function tries(): Tries
    {
        return new Tries($this->retries + 1, $this->conflicts + 1);
    }

    /**
     * How many retries the call has spent.
     */
    public function retries(): int
    {
        return $this->retries;
    }

    /**
     * Spend a retry, and return how many have been spent.
     */
    public function countRetry(): int
    {
        return ++$this->retries;
    }

    /**
     * Spend a conflict wait.
     */
    public function countConflict(): void
    {
        ++$this->conflicts;
    }

    /**
     * Note that the last attempt failed in a way that sending the request again can fix.
     */
    public function retryableFailure(): void
    {
        $this->lastFailureRetryable = true;
    }

    /**
     * Note that the last attempt was rate limited, which says nothing about whether the request itself would succeed.
     */
    public function rateLimitFailure(): void
    {
        $this->lastFailureRetryable = false;
    }

    /**
     * Whether the last attempt failed in a way that sending the request again can fix.
     */
    public function lastFailureRetryable(): bool
    {
        return $this->lastFailureRetryable;
    }

    /**
     * Note that the call gave up waiting for another request to release its key.
     */
    public function exhaustConflictBudget(): void
    {
        $this->conflictBudgetExhausted = true;
    }

    /**
     * Whether the call gave up waiting for another request to release its key, in this call or an earlier one.
     */
    public function conflictBudgetExhausted(): bool
    {
        return $this->conflictBudgetExhausted;
    }

    /**
     * Whether an attempt of the search may have created it, from the start of the call or since.
     */
    public function ambiguous(): bool
    {
        return $this->ambiguous;
    }

    /**
     * Keep the metadata of the last error response, for the wait timeout that may follow.
     */
    public function rememberMeta(ResponseMeta $meta): void
    {
        $this->lastMeta = $meta;
    }

    /**
     * The metadata of the last error response, or of the search's last poll when none came in this call.
     */
    public function lastMeta(): ?ResponseMeta
    {
        return $this->lastMeta;
    }

    /**
     * Note that the search may exist after the last attempt, when the call is one that creates it.
     */
    public function markAmbiguous(): void
    {
        if ($this->call->createsSearch()) {
            $this->ambiguous = true;
        }
    }

    /**
     * Ask that the next POST is asynchronous, when the search may exist.
     */
    public function markAsync(): void
    {
        if ($this->ambiguous) {
            $this->asyncRetry = true;
        }
    }

    /**
     * Whether the next POST is sent with `async: true`, because the call asks for it or a retry follows an unknown
     * outcome.
     */
    public function sendsAsync(): bool
    {
        return $this->asyncRetry || ($this->call->search()->asyncFirst ?? false);
    }

    /**
     * The IDs and times of the call so far.
     */
    public function identity(): RequestIdentity
    {
        return new RequestIdentity(
            $this->requestIds,
            $this->rayIds,
            $this->call->method(),
            $this->call->path(),
            $this->lastResponseAt,
            $this->lastAttemptAt ?? $this->startedAt,
        );
    }

    /**
     * What the error factory needs to know of the call so far.
     */
    public function facts(): CallFacts
    {
        return new CallFacts(
            $this->identity(),
            $this->attempts,
            $this->call->idempotencyKey(),
            $this->call->searchId(),
            $this->call->resumePage(),
            $this->unknownOutcome(),
        );
    }

    /**
     * The search that may exist after the call, or null while no attempt can have created one.
     */
    public function unknownOutcome(): ?UnknownOutcome
    {
        $search = $this->call->search();
        if (!$this->ambiguous || $search === null || $search->idempotencyKey === null) {
            return null;
        }

        return new UnknownOutcome(
            $search->idempotencyKey,
            $search->inputs,
            $search->firstSentAt,
            $this->conflictBudgetExhausted,
        );
    }

    /**
     * Keep the request and Ray ID of a response.
     */
    private function recordIds(Response $response): void
    {
        $requestId = $response->header('X-Request-Id');
        $rayId = $response->header('CF-Ray');
        if ($requestId !== null && $requestId !== '') {
            $this->requestIds[] = $requestId;
        }
        if ($rayId !== null && $rayId !== '') {
            $this->rayIds[] = $rayId;
        }
    }
}
