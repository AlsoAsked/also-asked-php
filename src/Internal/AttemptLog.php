<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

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
    public bool $ambiguous = false;
    public ?float $lastAttemptAt = null;
    public ?float $lastResponseAt = null;

    /** @var list<string> */
    private array $requestIds = [];

    /** @var list<string> */
    private array $rayIds = [];

    /**
     * @param float $startedAt the clock's time when the call began, which stands for the last attempt until one is sent
     */
    public function __construct(public readonly CallSpec $spec, private readonly float $startedAt) {}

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
            $this->spec->searchState?->markAmbiguous();
        }
    }

    public function markAsync(): void
    {
        if ($this->ambiguous) {
            $this->spec->searchState?->markAsyncRetry();
        }
    }
}
