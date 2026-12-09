<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * What one logical request is: its method and target, limits, bounds and the search it belongs to.
 *
 * @internal
 */
final readonly class CallSpec
{
    /**
     * @param null|array<string, mixed>  $body
     * @param null|\Closure(float): bool $asyncDecider decides whether an attempt sends `async: true`, given its time limit
     */
    private function __construct(
        public string $method,
        /** The path after the base URL, without the query; it names the request in messages. */
        public string $path,
        /** The path with its query, which the URL is built from. */
        public string $target,
        public Limits $limits,
        public ?Deadline $deadline,
        public ?array $body = null,
        public ?string $idempotencyKey = null,
        public bool $poll = false,
        public ?SearchState $searchState = null,
        public ?string $searchId = null,
        public ?\Closure $asyncDecider = null,
        public ?Deadline $conflictDeadline = null,
        public ?Deadline $waitDeadline = null,
        public ?string $deleteSearchId = null,
        public ?int $resumePage = null,
    ) {}

    /**
     * A read: `$target` is the path with its query, and `$path` names it in messages. `$resumePage` is the history
     * page a rate-limit error of the call carries, for iterateSearches() to resume from.
     */
    public static function get(string $path, string $target, Limits $limits, ?Deadline $deadline, ?int $resumePage = null): self
    {
        return new self('GET', $path, $target, $limits, $deadline, resumePage: $resumePage);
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
}
