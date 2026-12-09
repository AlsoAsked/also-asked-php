<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Error\RequestIdentity;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Model\ResponseMeta;

/**
 * What the attempts of one call have produced so far: their count, the retry budgets spent and the IDs seen.
 *
 * Only `Requester::execute()` creates one, and the error factory reads it.
 *
 * @internal
 */
final class AttemptLog
{
    public int $attemptNumber = 0;
    public int $retryNumber = 0;
    public int $conflictAttempt = 0;
    public bool $lastFailureRetryable = false;
    public ?float $lastAttemptAt = null;
    public ?float $lastResponseAt = null;

    /** Whether an attempt of the search may have created it, from the start of the call or since. */
    public bool $ambiguous;
    public bool $conflictBudgetExhausted;
    public ?ResponseMeta $lastMeta;
    private bool $asyncRetry = false;

    /** @var list<string> */
    private array $requestIds = [];

    /** @var list<string> */
    private array $rayIds = [];

    /**
     * @param float $startedAt the clock's time when the call began, which stands for the last attempt until one is sent
     */
    public function __construct(public readonly CallSpec $spec, private readonly float $startedAt)
    {
        $this->ambiguous = $spec->search->ambiguous ?? false;
        $this->conflictBudgetExhausted = $spec->search->conflictBudgetExhausted ?? false;
        $this->lastMeta = $spec->search?->lastMeta;
    }

    /**
     * The key of a search that may exist, or null while no attempt can have created it.
     */
    public function ambiguousKey(): ?string
    {
        return $this->ambiguous ? $this->spec->search?->idempotencyKey : null;
    }

    /**
     * Whether the next POST is sent with `async: true`, because the call asks for it or a retry follows an unknown outcome.
     */
    public function sendsAsync(): bool
    {
        return $this->asyncRetry || ($this->spec->search->asyncFirst ?? false);
    }

    public function identity(): RequestIdentity
    {
        return new RequestIdentity(
            $this->requestIds,
            $this->rayIds,
            $this->spec->method,
            $this->spec->path,
            $this->lastResponseAt,
            $this->lastAttemptAt ?? $this->startedAt,
        );
    }

    public function record(Response $response): void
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

    public function markAmbiguous(): void
    {
        if ($this->spec->isPost()) {
            $this->ambiguous = true;
        }
    }

    public function markAsync(): void
    {
        if ($this->ambiguous) {
            $this->asyncRetry = true;
        }
    }
}
