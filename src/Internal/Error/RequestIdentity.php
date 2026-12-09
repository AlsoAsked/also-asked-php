<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Internal\Time\Moment;

/**
 * The facts that identify a request in an error message: its request IDs, Ray IDs, method, path and times.
 *
 * @internal
 */
final readonly class RequestIdentity
{
    /**
     * @param list<string> $requestIds every `X-Request-Id` seen, in order
     * @param list<string> $rayIds every `CF-Ray` seen, in order
     * @param float $lastAttemptAt Unix seconds when the last attempt was sent
     * @param null|float $lastResponseAt Unix seconds when the last response arrived, or null when none did
     */
    public function __construct(
        public array $requestIds,
        public array $rayIds,
        public string $method,
        public string $path,
        public ?float $lastResponseAt,
        public float $lastAttemptAt,
    ) {}

    /**
     * The request-ID sentence every message ends with, with its leading space.
     */
    public function suffix(): string
    {
        $where = "{$this->method} {$this->path}.";
        if ($this->requestIds !== []) {
            return ' Request IDs: '.\implode(', ', $this->requestIds).'.';
        }
        if ($this->rayIds !== []) {
            $at = Moment::rfc3339At($this->lastResponseAt ?? $this->lastAttemptAt);

            $rayIds = $this->rayIds;

            return ' No request ID; Ray ID '.(string) \end($rayIds).", last response at {$at}, {$where}";
        }
        if ($this->lastResponseAt !== null) {
            return ' No request ID; last response at '.Moment::rfc3339At($this->lastResponseAt).", {$where}";
        }

        return ' No response; last attempt sent at '.Moment::rfc3339At($this->lastAttemptAt).", {$where}";
    }

    /**
     * The same identity with other Ray IDs.
     *
     * @param list<string> $rayIds
     */
    public function withRayIds(array $rayIds): self
    {
        return new self(
            $this->requestIds,
            $rayIds,
            $this->method,
            $this->path,
            $this->lastResponseAt,
            $this->lastAttemptAt,
        );
    }
}
