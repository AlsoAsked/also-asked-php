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
     * @param string $endpoint the HTTP method and path, such as `GET /account`
     * @param null|float $lastResponseAt Unix seconds when the last response arrived, or null when none did
     */
    public function __construct(
        public array $requestIds,
        public array $rayIds,
        public string $endpoint,
        public ?float $lastResponseAt,
        public float $lastAttemptAt,
    ) {}

    /**
     * The last request ID seen, or null when no response had one.
     */
    public function lastRequestId(): ?string
    {
        $requestIds = $this->requestIds;
        $last = \end($requestIds);

        return $last === false ? null : $last;
    }

    /**
     * The request-ID sentence every message ends with, with its leading space.
     */
    public function suffix(): string
    {
        $where = "{$this->endpoint}.";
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
     * The sentence of a call that sent nothing, with its leading space, in place of the request-ID sentence.
     */
    public function notSent(): string
    {
        return " No request was sent: the call's time limit had passed, {$this->endpoint}.";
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
            $this->endpoint,
            $this->lastResponseAt,
            $this->lastAttemptAt,
        );
    }
}
