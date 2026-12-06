<?php

declare(strict_types=1);

namespace AlsoAsked\Api;

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Internal\Stub;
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
        Stub::notImplemented();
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
        Stub::notImplemented();
    }

    /**
     * The environment the client calls: from the key prefix, or the asserted one.
     */
    public function environment(): Environment
    {
        Stub::notImplemented();
    }

    /**
     * Close the HTTP client the SDK created, if any. Optional; an injected client is left open.
     */
    public function close(): void
    {
        Stub::notImplemented();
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
        Stub::notImplemented();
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
        Stub::notImplemented();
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
        Stub::notImplemented();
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
        Stub::notImplemented();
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
        Stub::notImplemented();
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
        Stub::notImplemented();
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
        Stub::notImplemented();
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
        Stub::notImplemented();
    }

    /**
     * Create an idempotency key (a UUID v4) to store before calling performSearch() or startSearch().
     */
    public function newIdempotencyKey(): string
    {
        Stub::notImplemented();
    }
}
