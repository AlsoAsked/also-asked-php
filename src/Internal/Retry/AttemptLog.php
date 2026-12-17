<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Error\CallFacts;
use AlsoAsked\Api\Internal\Error\RequestIdentity;
use AlsoAsked\Api\Internal\Error\UnknownOutcome;
use AlsoAsked\Api\Internal\Error\WaitFacts;
use AlsoAsked\Api\Internal\Http\MetaCopy;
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

    private int $rateLimitStreak = 0;

    private int $conflicts = 0;

    private bool $hadRetryableFailure = false;

    private ?float $lastAttemptAt = null;

    private ?Sent $lastSent = null;

    private ?float $lastResponseAt = null;

    private ?ResponseMeta $pollMeta;

    private ?ResponseMeta $lastResponseMeta = null;

    private ?float $lastResponseRetryAfter = null;

    private bool $lastResponseConflict = false;

    private bool $asyncRetry = false;

    /** @var list<string> */
    private array $requestIds = [];

    /** @var list<string> */
    private array $rayIds = [];

    /**
     * A log of no attempts yet, for a call.
     *
     * What outlives the call, whether the search may exist and whether the key's wait ran out, goes to the call's
     * ledger as it happens.
     *
     * @param float $startedAt the clock's time when the call began, which stands for the last attempt until one is sent
     */
    public function __construct(private readonly Call $call, private readonly float $startedAt)
    {
        $this->pollMeta = $call->search()?->lastMeta();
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
     * Keep what an attempt sent and received: its times, the IDs of its response and the rest of its metadata.
     *
     * `Retry-After` is read as the response arrives, so the wait it gives doesn't shrink while the call goes on.
     */
    public function recordSent(Sent $sent): void
    {
        $this->lastAttemptAt = $sent->sentAt;
        $this->lastSent = $sent;
        $response = $sent->response;
        $this->rateLimitStreak = $response?->status === 429 ? $this->rateLimitStreak + 1 : 0;
        if ($response === null) {
            return;
        }
        $rayId = $response->observedRayId();
        $this->recordIds($response, $rayId);
        $this->lastResponseAt = $response->arrivedAt;
        $this->lastResponseMeta = $response->meta($this->call->idempotencyKey());
        if ($this->lastResponseMeta->rayId === null && $rayId !== null) {
            $this->lastResponseMeta = MetaCopy::withRayId($this->lastResponseMeta, $rayId);
        }
        $this->lastResponseRetryAfter = $response->retryAfter($response->arrivedAt);
        $this->lastResponseConflict = Policy::isConflict($response, $this->call);
    }

    /**
     * The last attempt as it ended, or null before the first.
     */
    public function lastSent(): ?Sent
    {
        return $this->lastSent;
    }

    /**
     * The 1-based numbers the next retry, the next conflict wait and the next 429 wait would have.
     *
     * A poll's 429 spends no retry, so its number is the run of 429s the poll has had, this response included.
     *
     * @return array{retry: int, conflict: int, rateLimit: int}
     */
    public function tries(): array
    {
        $rateLimit = $this->call->waitsOutRateLimit() ? $this->rateLimitStreak : $this->retries + 1;

        return ['retry' => $this->retries + 1, 'conflict' => $this->conflicts + 1, 'rateLimit' => \max(1, $rateLimit)];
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
     * Note that an attempt failed in a way that sending the request again can fix: no response, or a 5xx.
     */
    public function retryableFailure(): void
    {
        $this->hadRetryableFailure = true;
    }

    /**
     * Whether any attempt failed in a way that sending the request again can fix, in whatever order a 429 came.
     */
    public function hadRetryableFailure(): bool
    {
        return $this->hadRetryableFailure;
    }

    /**
     * Whether an attempt of the search may have created it, from the start of the call or since.
     */
    public function ambiguous(): bool
    {
        return $this->call->search()?->ambiguous() ?? false;
    }

    /**
     * Note that the search may exist after the last attempt, when the call is one that creates it.
     */
    public function markAmbiguous(): void
    {
        if ($this->call->createsSearch()) {
            $this->call->search()?->markAmbiguous();
        }
    }

    /**
     * Ask that the next POST is asynchronous, when the search may exist.
     */
    public function markAsync(): void
    {
        if ($this->ambiguous()) {
            $this->asyncRetry = true;
        }
    }

    /**
     * Whether the next POST is sent with `async: true`.
     *
     * That is so when the call asks for it or a retry follows an unknown outcome.
     */
    public function sendsAsync(): bool
    {
        return $this->asyncRetry || ($this->call->search()?->asyncFirst() ?? false);
    }

    /**
     * The IDs and times of the call so far.
     */
    public function identity(): RequestIdentity
    {
        return new RequestIdentity(
            $this->requestIds,
            $this->rayIds,
            $this->call->method().' '.$this->call->path(),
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
            $this->lastResponseMeta,
            $this->lastResponseRetryAfter,
            $this->call->searchKnown(),
            $this->lastResponseConflict,
        );
    }

    /**
     * The metadata of this request's last response, or null while none of its attempts got one.
     */
    public function lastResponseMeta(): ?ResponseMeta
    {
        return $this->lastResponseMeta;
    }

    /**
     * The metadata a wait timeout carries when the bound runs out between responses.
     *
     * Once this request has sent an attempt, it is the request's last response, or none when no attempt got one; an
     * earlier poll's response never stands in for it. Before then, it is the search's last poll.
     */
    public function waitMeta(): ?ResponseMeta
    {
        return $this->attempts > 0 ? $this->lastResponseMeta : $this->pollMeta;
    }

    /**
     * What a wait timeout of this request knows of it.
     */
    public function waitFacts(CallFacts $facts, ?ResponseMeta $meta, ?float $retryAfter): WaitFacts
    {
        return new WaitFacts(
            $facts->idempotencyKey,
            $this->call->search()?->lastSearch(),
            $facts->attempts > 0 ? $facts->identity : null,
            $meta ?? $this->waitMeta(),
            $retryAfter ?? $this->lastResponseRetryAfter,
            $facts->attempts,
        );
    }

    /**
     * The `Retry-After` of this request's last response in seconds, or null when it had none.
     */
    public function lastResponseRetryAfter(): ?float
    {
        return $this->lastResponseRetryAfter;
    }

    /**
     * The search that may exist after the call, or null while no attempt can have created one.
     */
    public function unknownOutcome(): ?UnknownOutcome
    {
        return $this->call->search()?->unknownOutcome();
    }

    /**
     * Keep the request and Ray ID of a response.
     */
    private function recordIds(Response $response, ?string $rayId): void
    {
        $requestId = $response->requestId();
        if ($requestId !== null) {
            $this->requestIds[] = $requestId;
        }
        if ($rayId !== null) {
            $this->rayIds[] = $rayId;
        }
    }
}
