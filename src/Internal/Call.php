<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * The state of one logical request: its attempts, retry budgets and the IDs its responses carried.
 *
 * @internal
 */
final class Call
{
    /** @var list<string> */
    public array $requestIds = [];

    /** @var list<string> */
    public array $rayIds = [];

    public int $attemptNumber = 0;
    public int $retryNumber = 0;
    public int $conflictAttempt = 0;
    public bool $lastFailureRetryable = false;
    public bool $ambiguous = false;
    public ?float $lastAttemptAt = null;
    public ?float $lastResponseAt = null;

    /**
     * @param null|array<string, mixed>  $body
     * @param null|\Closure(float): bool $asyncDecider decides whether an attempt sends `async: true`, given its time limit
     */
    private function __construct(
        public readonly string $method,
        /** The path after the base URL, without the query; it names the request in messages. */
        public readonly string $path,
        /** The path with its query, which the URL is built from. */
        public readonly string $target,
        public readonly Limits $limits,
        public readonly ?Deadline $deadline,
        public readonly ?array $body = null,
        public readonly ?string $idempotencyKey = null,
        public readonly bool $poll = false,
        public readonly ?SearchState $searchState = null,
        public readonly ?string $searchId = null,
        public readonly ?\Closure $asyncDecider = null,
        public readonly ?Deadline $conflictDeadline = null,
        public readonly ?Deadline $waitDeadline = null,
        public readonly ?string $deleteSearchId = null,
    ) {}

    /**
     * A read: `$target` is the path with its query, and `$path` names it in messages.
     */
    public static function get(string $path, string $target, Limits $limits, ?Deadline $deadline): self
    {
        return new self('GET', $path, $target, $limits, $deadline);
    }

    public static function delete(string $searchId, Limits $limits, ?Deadline $deadline): self
    {
        return new self('DELETE', "/search/{$searchId}", "/search/{$searchId}", $limits, $deadline, deleteSearchId: $searchId);
    }

    /**
     * The `POST /search` of a search call.
     *
     * @param array<string, mixed>  $body
     * @param \Closure(float): bool $asyncDecider
     */
    public static function post(
        Limits $limits,
        array $body,
        string $key,
        SearchState $state,
        \Closure $asyncDecider,
        ?Deadline $conflictDeadline,
        Deadline $waitDeadline,
        Deadline $deadline,
    ): self {
        return new self(
            'POST',
            '/search',
            '/search',
            $limits,
            $deadline,
            $body,
            $key,
            searchState: $state,
            asyncDecider: $asyncDecider,
            conflictDeadline: $conflictDeadline,
            waitDeadline: $waitDeadline,
        );
    }

    /**
     * One poll of a search that is being waited for.
     */
    public static function poll(string $searchId, Limits $limits, SearchState $state, ?string $key, Deadline $waitDeadline, Deadline $deadline): self
    {
        return new self(
            'GET',
            "/search/{$searchId}",
            "/search/{$searchId}",
            $limits,
            $deadline,
            idempotencyKey: $key,
            poll: true,
            searchState: $state,
            searchId: $searchId,
            waitDeadline: $waitDeadline,
        );
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function identity(): RequestIdentity
    {
        return new RequestIdentity(
            $this->requestIds,
            $this->rayIds,
            $this->method,
            $this->path,
            $this->lastResponseAt,
            $this->lastAttemptAt,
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
        if ($this->isPost()) {
            $this->ambiguous = true;
            if ($this->searchState !== null) {
                $this->searchState->ambiguous = true;
            }
        }
    }

    public function markAsync(): void
    {
        if ($this->searchState !== null && $this->ambiguous) {
            $this->searchState->asyncRetry = true;
        }
    }
}
