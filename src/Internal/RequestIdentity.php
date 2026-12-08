<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * The facts that identify a request in an error message: its request IDs, Ray IDs, method, path and times.
 *
 * @internal
 */
final readonly class RequestIdentity
{
    /**
     * @param list<string> $requestIds
     * @param list<string> $rayIds
     */
    public function __construct(
        public array $requestIds,
        public array $rayIds,
        public string $method,
        public string $path,
        public ?float $lastResponseAt = null,
        public ?float $lastAttemptAt = null,
    ) {}

    /**
     * The request-ID sentence every message ends with, with its leading space.
     */
    public function suffix(): string
    {
        if ($this->requestIds !== []) {
            return ' Request IDs: '.\implode(', ', $this->requestIds).'.';
        }
        if ($this->rayIds !== []) {
            $at = $this->lastResponseAt ?? $this->lastAttemptAt;

            $last = '';
            foreach ($this->rayIds as $rayId) {
                $last = $rayId;
            }

            return ' No request ID; Ray ID '.$last
                .', last response at '.Messages::moment($at).", {$this->method} {$this->path}.";
        }
        if ($this->lastResponseAt !== null) {
            return ' No request ID; last response at '.Messages::moment($this->lastResponseAt)
                .", {$this->method} {$this->path}.";
        }

        return ' No response; last attempt sent at '.Messages::moment($this->lastAttemptAt)
            .", {$this->method} {$this->path}.";
    }

    /**
     * @param list<string> $rayIds
     */
    public function withRayIds(array $rayIds): self
    {
        return new self($this->requestIds, $rayIds, $this->method, $this->path, $this->lastResponseAt, $this->lastAttemptAt);
    }
}
