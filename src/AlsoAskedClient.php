<?php

declare(strict_types=1);

namespace AlsoAsked\Api;

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Internal\Call;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Deadlines;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\ErrorFactory;
use AlsoAsked\Api\Internal\History;
use AlsoAsked\Api\Internal\Limits;
use AlsoAsked\Api\Internal\Requester;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\SearchFlow;
use AlsoAsked\Api\Internal\SearchLifecycle;
use AlsoAsked\Api\Internal\Transport;
use AlsoAsked\Api\Internal\TransportFactory;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\Model\SearchPage;
use AlsoAsked\Api\Model\SearchSummary;
use Psr\Http\Client\ClientInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A client for the AlsoAsked API v1.1.
 *
 * The API key's prefix picks the environment: `aa-live-` the live API, `aa-sandbox-` the sandbox. A client is
 * immutable and safe to share. Durations are in seconds.
 */
final class AlsoAskedClient
{
    private Config $config;
    private Seams $seams;
    private Deadlines $deadlines;
    private SearchFlow $flow;
    private Requester $requester;
    private SearchLifecycle $lifecycle;
    private History $history;

    /**
     * Create a client for an API key.
     *
     * @param string                                   $apiKey          the API key; never shown in messages or dumps
     * @param null|Environment                         $environment     an assertion: a key from the other environment is
     *                                                                  a ConfigurationException; pass Sandbox in tests
     * @param null|string                              $baseUrl         the origin plus the version path, for example a
     *                                                                  mock server's; turns off the key-prefix check.
     *                                                                  https, or http to a loopback host only
     * @param null|float|int                           $requestTimeout  seconds per attempt; the default is 130 for a
     *                                                                  synchronous performSearch() POST and 30 for the
     *                                                                  rest
     * @param int                                      $maxRetries      retries after no response, a 5xx or a 429; 0
     *                                                                  turns them off
     * @param float|int                                $maxRetryWait    the longest 429 Retry-After to sleep before a
     *                                                                  retry, in seconds; 0 raises at once
     * @param null|ClientInterface|HttpClientInterface $httpClient      the transport: a PSR-18 client, or a Symfony
     *                                                                  HttpClientInterface. The SDK sets the URL,
     *                                                                  headers, timeouts and no-redirect for Guzzle and
     *                                                                  Symfony; another client owns its timeouts and
     *                                                                  redirects
     * @param null|string                              $userAgentSuffix appended to the User-Agent after a space
     *
     * @throws ConfigurationException when the key, the environment or the base URL is invalid
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        ?Environment $environment = null,
        ?string $baseUrl = null,
        float|int|null $requestTimeout = null,
        int $maxRetries = 2,
        float|int $maxRetryWait = 60,
        ClientInterface|HttpClientInterface|null $httpClient = null,
        ?string $userAgentSuffix = null,
    ) {
        $this->boot(
            new Config($apiKey, $environment, $baseUrl, $requestTimeout, $maxRetries, $maxRetryWait, $userAgentSuffix),
            TransportFactory::create($httpClient),
            new Seams(),
        );
    }

    /**
     * The client's state without its key: the environment and base URL.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['environment' => $this->config->environment?->value, 'baseUrl' => $this->config->baseUrl];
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
        throw new \LogicException("An AlsoAskedClient can't be unserialized: it never serialises its API key. Create a new client.");
    }

    /**
     * Create a client from the `ALSOASKED_API_KEY` environment variable, and `ALSOASKED_BASE_URL` when it is set.
     *
     * A baseUrl passed here wins over `ALSOASKED_BASE_URL`. The other options are the constructor's.
     *
     * @param null|float|int $requestTimeout seconds
     * @param float|int      $maxRetryWait   seconds
     *
     * @throws ConfigurationException when `ALSOASKED_API_KEY` is unset or invalid
     */
    public static function fromEnv(
        ?Environment $environment = null,
        ?string $baseUrl = null,
        float|int|null $requestTimeout = null,
        int $maxRetries = 2,
        float|int $maxRetryWait = 60,
        ClientInterface|HttpClientInterface|null $httpClient = null,
        ?string $userAgentSuffix = null,
    ): self {
        $apiKey = self::env('ALSOASKED_API_KEY');
        if ($apiKey === null || $apiKey === '') {
            throw new ConfigurationException("ALSOASKED_API_KEY isn't set or is empty.");
        }
        if ($baseUrl === null) {
            $fromEnv = self::env('ALSOASKED_BASE_URL');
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
        );
    }

    /**
     * The environment the client calls: from the key prefix, or the asserted one.
     */
    public function environment(): ?Environment
    {
        return $this->config->environment;
    }

    /**
     * Close the HTTP client the SDK created, if any. Optional; an injected client is left open.
     */
    public function close(): void
    {
        // The SDK holds no connection of its own: the HTTP client it built closes with the client.
    }

    /**
     * Get the account the API key belongs to, with its credits.
     *
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time, bounding the whole call
     *                                                    with its retries and sleeps
     *
     * @throws AlsoAskedException
     */
    public function getAccount(\DateTimeInterface|float|int|null $deadline = null): Account
    {
        $call = Call::get('/account', '/account', Limits::from($this->config), $this->deadlines->bound($deadline));
        [$response, $meta] = $this->requester->execute($call);

        return $this->flow->account($response, $meta, $call);
    }

    /**
     * Get one page of the search history, newest first. Use iterateSearches() for all of it.
     *
     * @param null|int                          $page     the page number; the API's default is 1
     * @param null|int                          $count    searches per page, 1 to 100; the API's default is 10
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time
     *
     * @throws AlsoAskedException
     */
    public function listSearches(
        ?int $page = null,
        ?int $count = null,
        \DateTimeInterface|float|int|null $deadline = null,
    ): SearchPage {
        return $this->history->page($page, $count, $this->deadlines->seconds($deadline));
    }

    /**
     * Get a search with its results, in whatever state it is.
     *
     * @param string                            $searchId the search ID, ASCII letters and digits
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time; without one, reading a
     *                                                    large body is bounded only per gap
     *
     * @throws AlsoAskedException
     */
    public function getSearch(string $searchId, \DateTimeInterface|float|int|null $deadline = null): Search
    {
        $id = Config::searchId($searchId);
        $call = Call::get("/search/{$id}", "/search/{$id}", Limits::from($this->config), $this->deadlines->bound($deadline));
        [$response, $meta] = $this->requester->execute($call);

        return $this->flow->search($response, $meta, $call);
    }

    /**
     * Delete a search from the search history. Returns the response metadata.
     *
     * @param string                            $searchId the search ID, ASCII letters and digits
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time
     *
     * @throws AlsoAskedException
     */
    public function deleteSearch(string $searchId, \DateTimeInterface|float|int|null $deadline = null): ResponseMeta
    {
        $id = Config::searchId($searchId);
        $call = Call::delete($id, Limits::from($this->config), $this->deadlines->bound($deadline));
        [, $meta] = $this->requester->execute($call);

        return $meta;
    }

    /**
     * Perform a search and wait until it is complete: one credit per unique term without stored results at depth 1 or
     * 2, four at depth 3, and fresh charges every term.
     *
     * On the sandbox every term costs sandbox credits whatever fresh is, and terms that are equal after the API's
     * trimming count once. Unlike the API's operation, this waits: typically 15 to 30 seconds, and up to waitTimeout
     * (20 minutes). In a web request, use startSearch() and a webhook instead.
     *
     * If it throws SearchOutcomeUnknownException, the search may have been created and charged: call performSearch()
     * again with the same terms in the same order, the same options and the exception's idempotencyKey before its
     * retryBefore to get it without paying twice.
     *
     * @param list<string>|string               $terms       the terms, in order; a string is one term. Send trimmed
     *                                                       terms: the API trims and merges equal ones
     * @param null|SearchOptions                $options     the other search inputs, including the idempotency key
     * @param null|float|int                    $waitTimeout seconds for the whole call, polls included; default 1200
     * @param null|\DateTimeInterface|float|int $deadline    seconds from now, or a point in time
     *
     * @throws SearchOutcomeUnknownException when the search may exist; resend with its key
     * @throws AlsoAskedException
     */
    public function performSearch(
        array|string $terms,
        ?SearchOptions $options = null,
        float|int|null $waitTimeout = null,
        \DateTimeInterface|float|int|null $deadline = null,
    ): Search {
        return $this->lifecycle->run($terms, $options, $waitTimeout ?? Defaults::WAIT_TIMEOUT, $deadline, true);
    }

    /**
     * Start a search and return at once, before it is complete: one credit per unique term without stored results at
     * depth 1 or 2, four at depth 3, and fresh charges every term.
     *
     * On the sandbox every term costs sandbox credits whatever fresh is, and terms that are equal after the API's
     * trimming count once. Get the outcome from a webhook event or waitForSearch().
     *
     * If it throws SearchOutcomeUnknownException, the search may have been created and charged: call startSearch()
     * again with the same terms in the same order, the same options and the exception's idempotencyKey before its
     * retryBefore.
     *
     * @param list<string>|string               $terms    the terms, in order; a string is one term
     * @param null|SearchOptions                $options  the other search inputs, including the idempotency key
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time
     *
     * @throws SearchOutcomeUnknownException when the search may exist; resend with its key
     * @throws AlsoAskedException
     */
    public function startSearch(
        array|string $terms,
        ?SearchOptions $options = null,
        \DateTimeInterface|float|int|null $deadline = null,
    ): Search {
        return $this->lifecycle->run($terms, $options, Defaults::WAIT_TIMEOUT, $deadline, false);
    }

    /**
     * Wait until an existing search is complete, polling it.
     *
     * @param string                            $searchId    the search ID, ASCII letters and digits
     * @param null|float|int                    $waitTimeout seconds for the whole call; default 1200
     * @param null|\DateTimeInterface|float|int $deadline    seconds from now, or a point in time
     *
     * @throws AlsoAskedException
     */
    public function waitForSearch(
        string $searchId,
        float|int|null $waitTimeout = null,
        \DateTimeInterface|float|int|null $deadline = null,
    ): Search {
        $id = Config::searchId($searchId);

        return $this->lifecycle->waitFor($id, $waitTimeout ?? Defaults::WAIT_TIMEOUT, $deadline);
    }

    /**
     * Iterate over the whole search history, newest first, deleted searches included.
     *
     * A RateLimitException carries the page to resume from. To pace a long walk, use listSearches() and its
     * meta->rateLimit.
     *
     * @param null|int                          $page     the page to start from; default 1
     * @param null|int                          $count    searches per request, 1 to 100; default 100
     * @param null|\DateTimeInterface|float|int $deadline seconds from now, or a point in time, for the whole walk
     *
     * @return iterable<int, SearchSummary>
     *
     * @throws AlsoAskedException
     */
    public function iterateSearches(
        ?int $page = null,
        ?int $count = null,
        \DateTimeInterface|float|int|null $deadline = null,
    ): iterable {
        return $this->history->walk($page ?? 1, $count ?? Defaults::ITERATE_SEARCHES_COUNT, $this->deadlines->seconds($deadline));
    }

    /**
     * Create an idempotency key (a UUID v4) to store before calling performSearch() or startSearch().
     *
     * @throws InvalidArgumentException
     */
    public function newIdempotencyKey(): string
    {
        return Config::idempotencyKey($this->seams->newKey());
    }

    /**
     * Create a client over a transport and seams, for the conformance runner and the SDK's own tests.
     *
     * @internal
     */
    public static function withInternals(Config $config, Transport $transport, Seams $seams): self
    {
        $client = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $client->boot($config, $transport, $seams);

        return $client;
    }

    /**
     * The options and defaults the conformance construction check reads.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return Defaults::dump();
    }

    /**
     * The base URL the client sends to.
     *
     * @internal
     */
    public function baseUrl(): string
    {
        return $this->config->baseUrl;
    }

    private function boot(Config $config, Transport $transport, Seams $seams): void
    {
        $this->config = $config;
        $this->seams = $seams;
        $this->deadlines = new Deadlines($seams->clock);
        $errors = new ErrorFactory($seams->clock);
        $this->flow = new SearchFlow($errors);
        $this->requester = new Requester($config, $transport, $seams, $errors);
        $this->lifecycle = new SearchLifecycle($config, $seams, $this->requester, $this->flow, $errors, $this->deadlines);
        $this->history = new History($config, $seams, $this->requester, $this->flow, $errors);
    }

    private static function env(string $name): ?string
    {
        $value = \getenv($name);
        if (\is_string($value)) {
            return $value;
        }
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;

        return \is_string($value) ? $value : null;
    }
}
