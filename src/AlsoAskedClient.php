<?php

declare(strict_types=1);

namespace AlsoAsked\Api;

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Internal\CallbackLogger;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Engine;
use AlsoAsked\Api\Internal\Operation\Arguments;
use AlsoAsked\Api\Internal\Operation\CallOptions;
use AlsoAsked\Api\Internal\Operation\SearchRequest;
use AlsoAsked\Api\Internal\Tuning;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\Model\SearchPage;
use AlsoAsked\Api\Model\SearchSummary;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A client for the AlsoAsked API v1.1.
 *
 * The API key's prefix picks the environment: `aa-live-` the live API, `aa-sandbox-` the sandbox. A client is
 * immutable and safe to share. Durations are in seconds.
 */
final class AlsoAskedClient
{
    private Engine $engine;

    /**
     * Create a client for an API key.
     *
     * ```php
     * use AlsoAsked\Api\AlsoAskedClient;
     * use AlsoAsked\Api\Enum\Environment;
     *
     * $client = new AlsoAskedClient('aa-sandbox-...', Environment::Sandbox, maxRetries: 2);
     * ```
     *
     * @param string $apiKey the API key; never shown in the SDK's own messages or dumps
     * @param null|Environment $environment an assertion: a key from the other environment is a ConfigurationException;
     *                                      pass Sandbox in tests
     * @param null|string $baseUrl the origin plus the version path, for example a mock server's; turns off the
     *                             key-prefix check. https, or http to a loopback host only
     * @param null|float|int $requestTimeout total seconds per attempt, including the response body; the default is 130
     * @param int $maxRetries retries after no response, a 5xx or a 429; 0 turns them off
     * @param float|int $maxRetryWait the longest 429 Retry-After to sleep before a retry, in seconds; a longer one
     *                                raises at once, and 0 raises on any Retry-After.
     *                                Under the defaults a call blocks up to about 2.5 minutes (4.2 for a one-term
     *                                performSearch() POST); each method's doc gives its own. Each earlier attempt costs
     *                                up to the larger of its requestTimeout plus the backoff cap and this wait plus 1
     *                                second, so 0 doesn't shorten those times: a 429 with no Retry-After backs off
     * @param null|ClientInterface|HttpClientInterface $httpClient the transport: a PSR-18 client, or a Symfony
     *                                                             HttpClientInterface. The SDK sets the URL, headers,
     *                                                             timeouts and no-redirect for Guzzle and Symfony;
     *                                                             another client owns its timeouts and redirects, and a
     *                                                             client that follows redirects sends the `X-Api-Key`
     *                                                             header to the new host: turn redirects off in it.
     *                                                             A PSR-18 client's timeout is unknown to the SDK, so
     *                                                             performSearch() sends its first search POST as
     *                                                             `async: true` through one
     * @param null|string $userAgentSuffix appended to the User-Agent after a space
     * @param null|callable(string): void|LoggerInterface $logger receives one debug diagnostic per request attempt,
     *                                                            retry or response; its exceptions are caught and
     *                                                            dropped, and its messages never include the API key,
     *                                                            request or response bodies, or full headers
     *
     * @throws ConfigurationException when the key, the environment or the base URL is invalid
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        ?Environment $environment = null,
        ?string $baseUrl = null,
        float|int|null $requestTimeout = null,
        int $maxRetries = Defaults::MAX_RETRIES,
        float|int $maxRetryWait = Defaults::MAX_RETRY_WAIT,
        ClientInterface|HttpClientInterface|null $httpClient = null,
        ?string $userAgentSuffix = null,
        callable|LoggerInterface|null $logger = null,
    ) {
        $this->engine = ClientFactory::production(
            new Config(
                $apiKey,
                $environment,
                $baseUrl,
                new Tuning(
                    $requestTimeout,
                    $maxRetries,
                    $maxRetryWait,
                    $userAgentSuffix,
                    $logger instanceof LoggerInterface ? $logger : ($logger === null ? null : new CallbackLogger($logger)),
                ),
            ),
            $httpClient,
        );
    }

    /**
     * The client's state without its key: the environment and base URL.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'environment' => $this->engine->config->environment?->value,
            'baseUrl' => $this->engine->config->baseUrl,
        ];
    }

    /**
     * The same state as __debugInfo(): a client is serialised without its API key and can't be unserialised.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * Refuse: a client needs its API key, which serialisation never holds.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws \LogicException always
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException(
            "An AlsoAskedClient can't be unserialized: it never serialises its API key. Create a new client.",
        );
    }

    /**
     * Create a client from the `ALSOASKED_API_KEY` environment variable, and `ALSOASKED_BASE_URL` when it is set.
     *
     * A baseUrl passed here wins over `ALSOASKED_BASE_URL`. The other options are the constructor's.
     *
     * ```php
     * use AlsoAsked\Api\AlsoAskedClient;
     *
     * $client = AlsoAskedClient::fromEnv();
     * ```
     *
     * @param null|float|int $requestTimeout total seconds per attempt, including the response body
     * @param float|int $maxRetryWait seconds
     * @param null|callable(string): void|LoggerInterface $logger receives one debug diagnostic per request attempt,
     *                                                            retry or response; its exceptions are caught and
     *                                                            dropped, and its messages never include the API key,
     *                                                            request or response bodies, or full headers
     *
     * @throws ConfigurationException when `ALSOASKED_API_KEY` is unset or invalid
     */
    public static function fromEnv(
        ?Environment $environment = null,
        ?string $baseUrl = null,
        float|int|null $requestTimeout = null,
        int $maxRetries = Defaults::MAX_RETRIES,
        float|int $maxRetryWait = Defaults::MAX_RETRY_WAIT,
        ClientInterface|HttpClientInterface|null $httpClient = null,
        ?string $userAgentSuffix = null,
        callable|LoggerInterface|null $logger = null,
    ): self {
        $apiKey = Config::environmentVariable('ALSOASKED_API_KEY');
        if ($apiKey === null || $apiKey === '') {
            throw new ConfigurationException("ALSOASKED_API_KEY isn't set or is empty.");
        }
        if ($baseUrl === null) {
            $fromEnv = Config::environmentVariable('ALSOASKED_BASE_URL');
            $baseUrl = $fromEnv === '' ? null : $fromEnv;
        }

        return new self(
            $apiKey,
            $environment,
            $baseUrl,
            $requestTimeout,
            $maxRetries,
            $maxRetryWait,
            $httpClient,
            $userAgentSuffix,
            $logger,
        );
    }

    /**
     * The environment the client calls: from the key prefix, or the asserted one.
     *
     * ```php
     * if ($client->environment() === Environment::Sandbox) {
     *     echo "Using the sandbox\n";
     * }
     * ```
     */
    public function environment(): ?Environment
    {
        return $this->engine->config->environment;
    }

    /**
     * Get the account the API key belongs to, with its credits. Blocks up to about 2.5 minutes under the defaults.
     *
     * ```php
     * $account = $client->getAccount();
     * echo "{$account->credits} credits left\n";
     * ```
     *
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time, bounding the whole call
     *                                                    with its retries and sleeps
     * @param null|float|int $requestTimeout total seconds per attempt for this call, including the body, or null for the
     *                                       client's option
     * @param null|int $maxRetries retries for this call, or null for the client's option
     * @param null|float|int $maxRetryWait the longest 429 Retry-After this call sleeps, or null for the client's option
     *
     * @throws InvalidArgumentException
     * @throws AlsoAskedException
     */
    public function getAccount(
        \DateTimeInterface|float|int|null $deadline = null,
        float|int|null $requestTimeout = null,
        ?int $maxRetries = null,
        float|int|null $maxRetryWait = null,
    ): Account {
        $options = CallOptions::create($requestTimeout, $maxRetries, $maxRetryWait);

        return $this->engine->resources->account($deadline, $options);
    }

    /**
     * Get one page of the search history, newest first.
     *
     * Use iterateSearches() for all of it. Blocks up to about 2.5 minutes under the defaults.
     *
     * ```php
     * $page = $client->listSearches(page: 1, count: 20);
     * foreach ($page->results as $summary) {
     *     echo $summary->id, "\n";
     * }
     * ```
     *
     * @param null|int $page the page number; the API's default is 1
     * @param null|int $count searches per page, 1 to 100; the API's default is 10
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time
     * @param null|float|int $requestTimeout total seconds per attempt for this call, including the body, or null for the
     *                                       client's option
     * @param null|int $maxRetries retries for this call, or null for the client's option
     * @param null|float|int $maxRetryWait the longest 429 Retry-After this call sleeps, or null for the client's option
     *
     * @throws InvalidArgumentException
     * @throws AlsoAskedException
     */
    public function listSearches(
        ?int $page = null,
        ?int $count = null,
        \DateTimeInterface|float|int|null $deadline = null,
        float|int|null $requestTimeout = null,
        ?int $maxRetries = null,
        float|int|null $maxRetryWait = null,
    ): SearchPage {
        $options = CallOptions::create($requestTimeout, $maxRetries, $maxRetryWait);

        return $this->engine->history->page($page, $count, $deadline, $options);
    }

    /**
     * Get a search with its results, in whatever state it is. Blocks up to about 2.5 minutes under the defaults.
     *
     * ```php
     * $search = $client->getSearch('9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba');
     * echo $search->isComplete() ? "Done\n" : "Still running\n";
     * ```
     *
     * @param string $searchId the search ID, ASCII letters and digits
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time; without one, reading a
     *                                                    large body is bounded only per gap
     * @param null|float|int $requestTimeout total seconds per attempt for this call, including the body, or null for the
     *                                       client's option
     * @param null|int $maxRetries retries for this call, or null for the client's option
     * @param null|float|int $maxRetryWait the longest 429 Retry-After this call sleeps, or null for the client's option
     *
     * @throws InvalidArgumentException
     * @throws AlsoAskedException
     */
    public function getSearch(
        string $searchId,
        \DateTimeInterface|float|int|null $deadline = null,
        float|int|null $requestTimeout = null,
        ?int $maxRetries = null,
        float|int|null $maxRetryWait = null,
    ): Search {
        $options = CallOptions::create($requestTimeout, $maxRetries, $maxRetryWait);

        return $this->engine->resources->search(Arguments::searchId($searchId), $deadline, $options);
    }

    /**
     * Delete a search from the search history.
     *
     * Returns the response metadata. Blocks up to about 2.5 minutes under the defaults.
     *
     * ```php
     * $meta = $client->deleteSearch('9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba');
     * echo "Request {$meta->requestId}\n";
     * ```
     *
     * @param string $searchId the search ID, ASCII letters and digits
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time
     * @param null|float|int $requestTimeout total seconds per attempt for this call, including the body, or null for the
     *                                       client's option
     * @param null|int $maxRetries retries for this call, or null for the client's option
     * @param null|float|int $maxRetryWait the longest 429 Retry-After this call sleeps, or null for the client's option
     *
     * @throws InvalidArgumentException
     * @throws AlsoAskedException
     */
    public function deleteSearch(
        string $searchId,
        \DateTimeInterface|float|int|null $deadline = null,
        float|int|null $requestTimeout = null,
        ?int $maxRetries = null,
        float|int|null $maxRetryWait = null,
    ): ResponseMeta {
        $options = CallOptions::create($requestTimeout, $maxRetries, $maxRetryWait);

        return $this->engine->resources->delete(Arguments::searchId($searchId), $deadline, $options);
    }

    /**
     * Perform a search and wait until it is complete.
     *
     * It costs one credit per unique term without stored results at depth 1 or 2, four at depth 3, and fresh charges
     * every term.
     *
     * On the sandbox every term costs sandbox credits whatever fresh is, and terms that are equal after the API's
     * trimming count once. Unlike the API's operation, this waits: typically 15 to 30 seconds, and up to waitTimeout
     * (20 minutes). In a web request, use startSearch() and a webhook instead. The POST blocks up to about 4.2 minutes
     * for one term under the defaults, and the whole call never longer than waitTimeout.
     *
     * If it throws SearchOutcomeUnknownException, the search may have been created and charged: call performSearch()
     * again with the same terms in the same order, the same options and the exception's idempotencyKey before its
     * retryBefore to get it without paying twice.
     *
     * If a poll fails after the search was created, the exception has retryable false whatever its class and carries
     * its searchId, and its message says so: call waitForSearch() with that ID to keep waiting, and don't perform the
     * search again.
     *
     * ```php
     * use AlsoAsked\Api\SearchOptions;
     *
     * $search = $client->performSearch(['how to make cold brew'], new SearchOptions(depth: 2));
     * foreach ($search->queries as $query) {
     *     echo $query->term, "\n";
     * }
     * ```
     *
     * @param list<string>|string $terms the terms, in order; a string is one term. They are sent unchanged:
     *                                   identical terms are a ValidationException, and the API trims the others and
     *                                   merges those that become equal
     * @param null|SearchOptions $options the other search inputs, including the idempotency key
     * @param null|float|int $waitTimeout seconds for the whole call, polls included; default 1200
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time
     * @param null|float|int $requestTimeout total seconds per attempt for this call, including the body, or null for the
     *                                       client's option
     * @param null|int $maxRetries retries for this call, or null for the client's option
     * @param null|float|int $maxRetryWait the longest 429 Retry-After this call sleeps, or null for the client's option
     *
     * @throws InvalidArgumentException
     * @throws SearchOutcomeUnknownException when the search may exist; resend with its key
     * @throws AlsoAskedException
     */
    public function performSearch(
        array|string $terms,
        ?SearchOptions $options = null,
        float|int|null $waitTimeout = null,
        \DateTimeInterface|float|int|null $deadline = null,
        float|int|null $requestTimeout = null,
        ?int $maxRetries = null,
        float|int|null $maxRetryWait = null,
    ): Search {
        $callOptions = CallOptions::create($requestTimeout, $maxRetries, $maxRetryWait);
        $request = SearchRequest::create($terms, $options, $this->engine->seams);

        return $this->engine->lifecycle->perform($request, $waitTimeout ?? Defaults::WAIT_TIMEOUT, $deadline, $callOptions);
    }

    /**
     * Start a search and return at once, before it is complete.
     *
     * It costs one credit per unique term without stored results at depth 1 or 2, four at depth 3, and fresh charges
     * every term.
     *
     * On the sandbox every term costs sandbox credits whatever fresh is, and terms that are equal after the API's
     * trimming count once. Get the outcome from a webhook event or waitForSearch(). Blocks up to about 2.8 minutes
     * under the defaults.
     *
     * If it throws SearchOutcomeUnknownException, the search may have been created and charged: call performSearch()
     * with the same terms in the same order, the same options and the exception's idempotencyKey before its
     * retryBefore to get it without paying twice.
     *
     * ```php
     * use AlsoAsked\Api\SearchOptions;
     *
     * $key = $client->newIdempotencyKey();
     * $search = $client->startSearch(['how to make cold brew'], new SearchOptions(idempotencyKey: $key));
     * echo $search->id, "\n";
     * ```
     *
     * @param list<string>|string $terms the terms, in order; a string is one term. They are sent unchanged:
     *                                   identical terms are a ValidationException, and the API trims the others and
     *                                   merges those that become equal
     * @param null|SearchOptions $options the other search inputs, including the idempotency key
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time
     * @param null|float|int $requestTimeout total seconds per attempt for this call, including the body, or null for the
     *                                       client's option
     * @param null|int $maxRetries retries for this call, or null for the client's option
     * @param null|float|int $maxRetryWait the longest 429 Retry-After this call sleeps, or null for the client's option
     *
     * @throws InvalidArgumentException
     * @throws SearchOutcomeUnknownException when the search may exist; resend with its key
     * @throws AlsoAskedException
     */
    public function startSearch(
        array|string $terms,
        ?SearchOptions $options = null,
        \DateTimeInterface|float|int|null $deadline = null,
        float|int|null $requestTimeout = null,
        ?int $maxRetries = null,
        float|int|null $maxRetryWait = null,
    ): Search {
        $callOptions = CallOptions::create($requestTimeout, $maxRetries, $maxRetryWait);
        $request = SearchRequest::create($terms, $options, $this->engine->seams);

        return $this->engine->lifecycle->start($request, $deadline, $callOptions);
    }

    /**
     * Wait until an existing search is complete, polling it. Blocks up to waitTimeout, 20 minutes by default.
     *
     * ```php
     * $search = $client->waitForSearch('9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba', waitTimeout: 300);
     * echo count($search->queries), " terms\n";
     * ```
     *
     * @param string $searchId the search ID, ASCII letters and digits
     * @param null|float|int $waitTimeout seconds for the whole call; default 1200
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time
     * @param null|float|int $requestTimeout total seconds per attempt for this call, including the body, or null for the
     *                                       client's option
     * @param null|int $maxRetries retries for this call, or null for the client's option
     * @param null|float|int $maxRetryWait the longest 429 Retry-After this call sleeps, or null for the client's option
     *
     * @throws InvalidArgumentException
     * @throws AlsoAskedException
     */
    public function waitForSearch(
        string $searchId,
        float|int|null $waitTimeout = null,
        \DateTimeInterface|float|int|null $deadline = null,
        float|int|null $requestTimeout = null,
        ?int $maxRetries = null,
        float|int|null $maxRetryWait = null,
    ): Search {
        $options = CallOptions::create($requestTimeout, $maxRetries, $maxRetryWait);
        $id = Arguments::searchId($searchId);

        return $this->engine->lifecycle->waitFor($id, $waitTimeout ?? Defaults::WAIT_TIMEOUT, $deadline, $options);
    }

    /**
     * Iterate over the whole search history, newest first, deleted searches included.
     *
     * A RateLimitException carries the page to resume from. To pace a long walk, use listSearches() and its
     * meta->rateLimit. Each page request blocks up to about 2.5 minutes under the defaults.
     *
     * ```php
     * foreach ($client->iterateSearches(count: 100) as $summary) {
     *     echo $summary->id, "\n";
     * }
     * ```
     *
     * @param null|int $page the page to start from; default 1
     * @param null|int $count searches per request, 1 to 100; default 100
     * @param null|\DateTimeInterface|float|int $deadline seconds from now bounding each page request, or a point in
     *                                                    time bounding the whole walk
     * @param null|float|int $requestTimeout total seconds per attempt for each page request, including the body, or
     *                                       null for the client's option
     * @param null|int $maxRetries retries for each page request, or null for the client's option
     * @param null|float|int $maxRetryWait the longest 429 Retry-After each page request sleeps, or null for the client's
     *                                     option
     *
     * @return iterable<int, SearchSummary>
     *
     * @throws InvalidArgumentException
     * @throws AlsoAskedException
     */
    public function iterateSearches(
        ?int $page = null,
        ?int $count = null,
        \DateTimeInterface|float|int|null $deadline = null,
        float|int|null $requestTimeout = null,
        ?int $maxRetries = null,
        float|int|null $maxRetryWait = null,
    ): iterable {
        $options = CallOptions::create($requestTimeout, $maxRetries, $maxRetryWait);

        return $this->engine->history->walk(
            $page ?? 1,
            $count ?? Defaults::ITERATE_SEARCHES_COUNT,
            $deadline,
            $options,
        );
    }

    /**
     * Create an idempotency key (a UUID v4) to store before calling performSearch() or startSearch().
     *
     * The key is generated locally and sends nothing.
     *
     * ```php
     * $key = $client->newIdempotencyKey();
     * // Store $key with the job, then pass it as SearchOptions::$idempotencyKey.
     * ```
     *
     * @throws InvalidArgumentException
     */
    public function newIdempotencyKey(): string
    {
        return Arguments::idempotencyKey($this->engine->seams->newKey());
    }
}
