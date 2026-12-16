<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Internal\Time\Deadline;

/**
 * The parts of a call that most kinds share: a request with no body, no search and no special retry rules.
 *
 * @internal
 */
abstract readonly class BaseCall implements Call
{
    public function __construct(
        private string $method,
        private string $path,
        private string $target,
        private Limits $limits,
        private CallBounds $bounds,
    ) {}

    #[\Override]
    public function method(): string
    {
        return $this->method;
    }

    #[\Override]
    public function path(): string
    {
        return $this->path;
    }

    #[\Override]
    public function target(): string
    {
        return $this->target;
    }

    #[\Override]
    public function limits(): Limits
    {
        return $this->limits;
    }

    #[\Override]
    public function bounds(): CallBounds
    {
        return $this->bounds;
    }

    #[\Override]
    public function firstAttemptBounds(): CallBounds
    {
        return $this->bounds;
    }

    #[\Override]
    public function idempotencyKey(): ?string
    {
        return null;
    }

    #[\Override]
    public function search(): ?SearchLedger
    {
        return null;
    }

    #[\Override]
    public function searchId(): ?string
    {
        return null;
    }

    #[\Override]
    public function resumePage(): ?int
    {
        return null;
    }

    #[\Override]
    public function createsSearch(): bool
    {
        return false;
    }

    #[\Override]
    public function waitsOutRateLimit(): bool
    {
        return false;
    }

    #[\Override]
    public function searchKnown(): bool
    {
        return false;
    }

    #[\Override]
    public function conflictBound(): ?Deadline
    {
        return null;
    }

    #[\Override]
    public function payload(float $timeout, AttemptLog $log): array
    {
        return ['json' => null, 'headers' => [], 'timeout' => $timeout];
    }

    #[\Override]
    public function confirmation(float $timeout): ?Call
    {
        return null;
    }
}
