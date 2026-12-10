# AlsoAsked PHP SDK

Package `alsoasked/also-asked-php`, import `AlsoAsked\Api\AlsoAskedClient`

This is a pre-release; names may change before 1.0.0 (for this package, before 2.0.0). Version 2 is a hand-written SDK
for the AlsoAsked API v1.1. Version 1 targets API v1, is no longer maintained, and lives on the
[`1.x` branch](https://github.com/AlsoAsked/also-asked-php/tree/1.x).

## Install

```sh
composer require alsoasked/also-asked-php guzzlehttp/guzzle
```

Needs PHP 8.3 or later and an HTTP client: Guzzle 7.17.4 or later (or 8), or `symfony/http-client` 7.4 or later. A
Symfony client you wrap as `Psr18Client`
also needs `nyholm/psr7` (or `guzzlehttp/psr7`), and you turn redirects off in it (`'max_redirects' => 0`): a default
`Psr18Client` follows them and would send your API key to the new host.

Create a sandbox key at <https://alsoasked.com/developer/keys> (any plan) and set `ALSOASKED_API_KEY`:

```php
use AlsoAsked\Api\AlsoAskedClient;

$client = AlsoAskedClient::fromEnv();
```

## Quick start

Perform a search and print each term with its questions, or its status:

<!-- snippet: quickstart -->
```php
use AlsoAsked\Api\AlsoAskedClient;

$client = AlsoAskedClient::fromEnv();
$search = $client->performSearch(['how to make cold brew']);

foreach ($search->queries as $query) {
    echo $query->term, "\n";
    if (!$query->isSuccess()) {
        echo "  Status: {$query->status->value}\n";

        continue;
    }
    foreach ($query->resultsDepthFirst() as $result) {
        echo "  {$result->question}\n";
    }
}
echo 'Credits left: ', $search->meta->credits ?? 'unknown', "\n";
```

`performSearch()` waits until the search is complete, typically 15 to 30 seconds. A search with the status `success`
can still have terms with the status `no_results` or `error`, so check each query. Match queries to your terms by
`$query->term`: the API trims terms and merges terms that are equal after trimming, so send trimmed terms.

## Configuration

The key's prefix picks the API: `aa-live-` the live API, `aa-sandbox-` the sandbox. Pass options as named arguments
to the constructor or to `fromEnv()`. Durations are in seconds.

| Option | Default | Meaning |
|---|---|---|
| `environment` | from the key | An assertion: a key from the other environment is a `ConfigurationException`. Pass `Environment::Sandbox` in tests. |
| `baseUrl` | from the key | The origin plus the version path, for example a mock server's; turns off the key-prefix check. `fromEnv()` also reads `ALSOASKED_BASE_URL`. |
| `requestTimeout` | 130 for a synchronous search, else 30 | Per attempt, until the response headers arrive (see Network for how each HTTP client applies it). |
| `maxRetries` | 2 | Retries after no response, a 5xx or a 429; 0 turns them off. |
| `maxRetryWait` | 60 | The longest 429 `Retry-After` to sleep before a retry; a longer one raises at once. |
| `httpClient` | Guzzle or Symfony, whichever is installed | A PSR-18 client or a Symfony `HttpClientInterface`. |
| `userAgentSuffix` | none | Appended to the User-Agent. |

Language and region codes are case-sensitive and are the API's codes (`iw`, not `he`, for Hebrew), so use the
`Language` and `Region` cases. A request body over 8 MB gets an HTML 413, thrown as `ApiException`.

## Errors

Every exception extends `AlsoAsked\Api\Exception\AlsoAskedException`. Several class names (`ValidationException`,
`AuthenticationException`, `ServerException`...) also exist in Laravel, Symfony or Guzzle, so alias the namespace:

<!-- snippet: handle_errors -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception as AlsoAsked;

$report = static function (AlsoAsked\AlsoAskedException $e): void {
    printf(
        "%s: %s\n  request ID %s, Ray ID %s, retryable %s\n",
        $e::class,
        $e->getMessage(),
        $e->requestId ?? 'none',
        $e->rayId ?? 'none',
        $e->retryable ? 'yes' : 'no',
    );
};

try {
    $client = AlsoAskedClient::fromEnv();
    $search = $client->performSearch(['how to make cold brew']);
    echo "Search {$search->id} is complete\n";
} catch (AlsoAsked\SearchOutcomeUnknownException $e) {
    $report($e);
    echo "Resend the same terms and options with the key {$e->idempotencyKey}, not a new search\n";
} catch (AlsoAsked\SearchWaitTimeoutException $e) {
    $report($e);
    echo "Still running: call waitForSearch() with {$e->searchId}\n";
} catch (AlsoAsked\SearchDeletedException $e) {
    $report($e);
} catch (AlsoAsked\ValidationException $e) {
    $report($e);
    foreach ($e->fieldErrors as $fieldError) {
        echo "  {$fieldError->field}: {$fieldError->message}\n";
    }
} catch (AlsoAsked\IdempotencyKeyMismatchException $e) {
    $report($e);
} catch (AlsoAsked\AuthenticationException $e) {
    $report($e);
} catch (AlsoAsked\InsufficientPlanException $e) {
    $report($e);
} catch (AlsoAsked\InsufficientCreditsException $e) {
    $report($e);
} catch (AlsoAsked\BadRequestException $e) {
    $report($e);
} catch (AlsoAsked\NotFoundException $e) {
    $report($e);
} catch (AlsoAsked\UnknownEndpointException $e) {
    $report($e);
} catch (AlsoAsked\MethodNotAllowedException $e) {
    $report($e);
} catch (AlsoAsked\RateLimitException $e) {
    $report($e);
    echo 'Retry after ', $e->retryAfter ?? 'a few', " seconds\n";
} catch (AlsoAsked\ServerException $e) {
    $report($e);
} catch (AlsoAsked\ApiException $e) {
    $report($e);
    echo "HTTP {$e->statusCode}\n";
} catch (AlsoAsked\UnexpectedResponseException $e) {
    $report($e);
} catch (AlsoAsked\ApiTimeoutException $e) {
    $report($e);
} catch (AlsoAsked\ApiConnectionException $e) {
    $report($e);
} catch (AlsoAsked\ConfigurationException $e) {
    $report($e);
} catch (AlsoAsked\InvalidArgumentException $e) {
    $report($e);
    echo "Check the argument {$e->argument}\n";
} catch (AlsoAsked\AlsoAskedException $e) {
    // A class a newer version of the SDK adds.
    $report($e);
}
```

`retryable` says whether sending the same call again is safe. It is false on `SearchOutcomeUnknownException`: calling
`performSearch()` again would generate a new idempotency key and could charge a second search. Give support the
request ID, or the Ray ID when there is none.

## Retrying yourself

The SDK already retries connection failures, 5xx responses and short 429 waits. For your own retry loop, create the
idempotency key once, outside the loop, and pass it in `SearchOptions(idempotencyKey: ...)` on every attempt with the
same terms in the same order. A search exists under its key for 24 hours, counted from the first request; the 24 hours
restart when a request takes over a claim that was abandoned (the server's hold on a key while it creates the search,
freed after 6 minutes). Keys are per team member and per API (live or sandbox), and are shared across that member's API
keys. A repeat within that time returns the search the key created, without charging again.

<!-- snippet: retry_loop -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\ApiException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\SearchOptions;

$terms = ['When to plant out broad beans?'];
$client = AlsoAskedClient::fromEnv(maxRetries: 0);
$options = new SearchOptions(idempotencyKey: $client->newIdempotencyKey());
$search = null;

for ($attempt = 0; $attempt < 3; ++$attempt) {
    try {
        $search = $client->performSearch($terms, $options);

        break;
    } catch (SearchOutcomeUnknownException $e) {
        if ($attempt === 2) {
            throw $e;
        }
        echo 'Attempt ', $attempt + 1, " had an unknown outcome; resending with the same key\n";
        sleep(2 ** $attempt);
    } catch (ApiException $e) {
        if (!$e->retryable || $attempt === 2) {
            throw $e;
        }
        echo 'Attempt ', $attempt + 1, " failed; retryable\n";
        sleep(2 ** $attempt);
    }
}

if ($search !== null) {
    echo "Search {$search->id}: {$search->status?->value}\n";
}
```

After a `SearchOutcomeUnknownException`, the search may exist. Resend the same terms and options with the exception's
key before `retryBefore`:

<!-- snippet: safe_resend -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\SearchOptions;

$client = AlsoAskedClient::fromEnv(maxRetries: 0);

try {
    $search = $client->performSearch(['When to plant out broad beans?']);
} catch (SearchOutcomeUnknownException $e) {
    // The key replays the search for 24 hours; after that a resend would start, and charge, a new one.
    if (new DateTimeImmutable() >= $e->retryBefore) {
        throw $e;
    }
    echo "Outcome unknown; resending with the same key\n";
    $sent = $e->searchInputs->options;
    $search = $client->performSearch(
        $e->searchInputs->terms,
        new SearchOptions(
            language: $sent?->language,
            region: $sent?->region,
            depth: $sent?->depth,
            fresh: $sent?->fresh,
            notifyWebhooks: $sent?->notifyWebhooks,
            coordinates: $sent?->coordinates,
            idempotencyKey: $e->idempotencyKey,
        ),
    );
}
echo "Search {$search->id}: {$search->status?->value}\n";
```

## Queue jobs

Store the idempotency key with the job, so a redelivered job or a re-run gets the search it already paid for. This is
the Laravel job; the Symfony Messenger handler is in
[`examples/jobs/symfony_messenger.php`](https://github.com/AlsoAsked/also-asked-php/blob/main/examples/jobs/symfony_messenger.php):

<!-- snippet: queue_job_laravel -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\SearchOptions;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Psr\Log\LoggerInterface;

final class RunSearch implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * performSearch() can block for 20 minutes, and a Laravel worker stops a job after 60 seconds by default.
     * Keep the queue connection's `retry_after` above this, or the job is redelivered while it still runs.
     */
    public int $timeout = 1500;

    /**
     * Keep the idempotency key with the job, so a retry or a redelivery can't charge twice.
     *
     * @param list<string> $terms
     */
    public function __construct(
        public readonly array $terms,
        public readonly string $key,
    ) {}

    /**
     * Create the key when the job is dispatched, not when it runs.
     *
     * @param list<string> $terms
     *
     * @throws InvalidArgumentException
     */
    public static function enqueue(AlsoAskedClient $client, array $terms): void
    {
        self::dispatch($terms, $client->newIdempotencyKey());
    }

    /**
     * Run the search; an unknown outcome is thrown so the queue retries the job with the same key.
     *
     * @throws AlsoAskedException
     */
    public function handle(AlsoAskedClient $client, LoggerInterface $logger): void
    {
        try {
            $search = $client->performSearch($this->terms, new SearchOptions(idempotencyKey: $this->key));
        } catch (SearchOutcomeUnknownException $e) {
            $logger->warning('AlsoAsked search outcome unknown; retrying with the same key', ['key' => $this->key]);

            throw $e;
        }
        $logger->info("{$search->id}: {$search->status?->value}");
    }
}
```

## Webhooks

Verify a webhook request inside the request handler, then queue the search ID. A delivery can be hundreds of megabytes
(a 1,000-term depth-3 search is about 250 MB), and PHP answers a body over `post_max_size` (8M by default) with a 413
before your code runs. Set it in `php.ini` or the FPM pool, to more than your largest search, with `memory_limit` about
three times that:

```ini
post_max_size = 512M
memory_limit = 1536M
```

In Laravel, also keep the route out of CSRF protection, with `routes/api.php` (`php artisan install:api` creates it) or
`preventRequestForgery(except: [...])`:

<!-- snippet: webhook_laravel -->
```php
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception as AlsoAsked;
use AlsoAsked\Api\Webhooks;
use App\Jobs\ProcessFinishedSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

// Before you deploy:
// 1. Raise post_max_size (php.ini or the FPM pool) above your largest search. PHP's 8M default answers a larger
//    delivery with a 413 from Laravel's ValidatePostSize, and this handler never runs.
// 2. Keep the route out of CSRF protection. Put it in routes/api.php (run `php artisan install:api` if your app has
//    none), or exempt it with `$middleware->preventRequestForgery(except: ['alsoasked/webhook'])`. In Laravel 13
//    `withoutMiddleware([ValidateCsrfToken::class])` doesn't remove it.
Route::post('/alsoasked/webhook', static function (Request $request): Response {
    try {
        $event = Webhooks::verify(
            $request->getContent(),
            $request->headers->all(),
            config()->string('services.alsoasked.webhook_signing_key'),
        );
    } catch (AlsoAsked\WebhookVerificationException $e) {
        return response()->noContent(401);
    } catch (AlsoAsked\WebhookMalformedBodyException $e) {
        // Authentic but unusable: a retry would send the same body, so answer 2xx.
        Log::warning('AlsoAsked webhook body could not be read', ['error' => $e->getMessage()]);

        return response()->noContent();
    }

    // One signing key signs live and sandbox events: ignore the other environment's.
    $expected = app()->isProduction() ? Environment::Live : Environment::Sandbox;
    if ($event->environment !== null && !$event->environment->is($expected)) {
        return response()->noContent();
    }
    // A v1 body has no environment: accept it only for a search this app made. Record each one when you start it, for
    // example `Cache::put("alsoasked:search:{$search->id}", true, now()->addDay())` after startSearch().
    if ($event->environment === null && !Cache::has("alsoasked:search:{$event->search->id}")) {
        return response()->noContent();
    }

    // Queue the search ID, never the raw request; the job branches on the search's status.
    ProcessFinishedSearch::dispatch($event->search->id, $event->eventId);

    return response()->noContent();
});
```

The signing key comes from `ALSOASKED_WEBHOOK_SIGNING_KEY` through `config/services.php`. Handlers for other
frameworks are in [`examples/webhooks/`](https://github.com/AlsoAsked/also-asked-php/tree/main/examples/webhooks):

| Framework | Raw body | Body size limit |
|---|---|---|
| [Laravel](https://github.com/AlsoAsked/also-asked-php/tree/main/examples/webhooks/laravel) | `$request->getContent()` | `ValidatePostSize` answers 413 above PHP's `post_max_size` (8M by default); raise it before you deploy. |
| [Symfony](https://github.com/AlsoAsked/also-asked-php/tree/main/examples/webhooks/symfony) | `$request->getContent()` | None in Symfony; PHP's `memory_limit` and your web server's limit apply (nginx `client_max_body_size`). |

Delivery facts:

- AlsoAsked waits 30 seconds in total for each delivery, so receive, verify and answer within that time. A handler
  that answers after 30 seconds may still have received the event, and it is sent again with the same event ID. A
  250 MB depth-3 body needs about 67 Mbit/s to arrive in 30 seconds, so for very large searches set
  `notifyWebhooks: false` and poll instead.
- Answer with an empty or tiny body: a response body over 1 MiB fails the delivery.
- Redirects aren't followed, and HTTPS endpoints need a valid certificate from a public CA with its full chain; a
  self-signed or expired certificate fails every attempt.
- There are up to 10 attempts over about 45 minutes, then no redelivery. Each retry has a new timestamp and signature,
  the same event ID and a body rebuilt from the current search state, so deduplicate on `$event->eventId`, process
  idempotently on `$event->search->id` and `$event->search->status` (the SDK keeps no dedupe store), and branch on
  `$event->search->status`, never on the event type header.
- Never queue the raw request to verify later: a queue that lags more than 5 minutes fails the timestamp check after
  your 2xx has stopped the retries.
- Regenerating the signing key replaces it at once for every endpoint; deliveries signed with the new key fail until the
  handler has it, and the retries over about 45 minutes cover the change.

## Rate limits

The API allows 200 requests per rolling 5 minutes per API key and per IP address, and every request counts, retries
and polls included. `meta->rateLimit` on each response says what is left. A `RateLimitException` carries `retryAfter`
in seconds. In serverless or other short-lived handlers, set `maxRetryWait: 0`, bound each call with the `deadline`
argument, and prefer `startSearch()` plus a webhook to `performSearch()`.

<!-- snippet: rate_limits -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\RateLimitException;

// The client waits out a 429 that asks for 60 seconds or less, then reads the budget from the response headers.
$client = AlsoAskedClient::fromEnv(maxRetryWait: 60);

try {
    $account = $client->getAccount();
} catch (RateLimitException $e) {
    echo "Rate limited; retry after {$e->retryAfter} seconds\n";

    throw $e;
}

if ($account->meta->rateLimit !== null) {
    $rate = $account->meta->rateLimit;
    echo "{$rate->remaining} of {$rate->limit} requests left\n";
}
echo "Credits: {$account->credits}\n";
```

## Large bodies

A search of 1,000 terms is about 67 MB at depth 2 and about 250 MB at depth 3. Decoding needs several times the body
size in memory. Decoding a generated 1,000-term depth-3 body of 45 MB peaked at about 130 MB, with the body itself in
memory, taking under a second (`tools/memory-budget.php`). Set `memory_limit` to about three times the largest body
you expect, so about 750 MB for a 250 MB search, or use `notifyWebhooks: false` and split the terms across several searches.

## Blocking times

The worst case under the defaults, to the last response headers:

| Operation | Worst case |
|---|---|
| `getAccount()`, `listSearches()`, `getSearch()`, `deleteSearch()` | about 2.5 minutes |
| `startSearch()` | about 2.8 minutes |
| `performSearch()` with one term, the POST | about 4.2 minutes |
| `performSearch()` and `waitForSearch()`, the whole call | 20 minutes (`waitTimeout`) |

Reading a large body adds time that only the body inactivity limit bounds, per gap. The `deadline` argument (seconds
from now, or a point in time) is the only total bound of a call:

<!-- snippet: timeouts_and_cancellation -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\SearchOptions;

$terms = ['When to plant out broad beans?'];
$client = AlsoAskedClient::fromEnv();

// Created before the call, so it survives a timeout.
$key = $client->newIdempotencyKey();
$options = new SearchOptions(idempotencyKey: $key);

// Production: leave requestTimeout at its default; 0.001 exercises the timeout path here.
$impatient = AlsoAskedClient::fromEnv(requestTimeout: 0.001, maxRetries: 0);

try {
    $impatient->performSearch($terms, $options, deadline: 30);
} catch (SearchOutcomeUnknownException $e) {
    echo 'Outcome unknown; the error carries the key: ', $e->idempotencyKey === $key ? 'true' : 'false', "\n";
}

$search = $client->performSearch($terms, $options);
echo "Search {$search->id}: {$search->status?->value}\n";
```

In a serverless function, set `maxRetryWait: 0`, bound each call with `deadline` and let a webhook carry the result:

<!-- snippet: serverless -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\SearchOptions;

// A 429 that asks for a wait is raised at once, and a deadline bounds each call; the webhook carries the result.
$client = AlsoAskedClient::fromEnv(maxRetryWait: 0);

return static function (array $event) use ($client): array {
    $body = json_decode(is_string($event['body'] ?? null) ? $event['body'] : '{}', true, 512, JSON_THROW_ON_ERROR);
    $terms = is_array($body) && is_array($body['terms'] ?? null)
        ? array_values(array_filter($body['terms'], is_string(...)))
        : ['When to plant out broad beans?'];

    try {
        $search = $client->startSearch($terms, new SearchOptions(notifyWebhooks: true), deadline: 10);
    } catch (RateLimitException $e) {
        return ['statusCode' => 429, 'body' => (string) $e->retryAfter];
    } catch (AlsoAskedException $e) {
        return ['statusCode' => 500, 'body' => $e->getMessage()];
    }

    return ['statusCode' => 202, 'body' => $search->id];
};
```

## Network

The SDK never follows redirects. With no `httpClient`, it builds Guzzle when installed, otherwise Symfony
HttpClient, and sets timeouts and no-redirect on each request. Any other PSR-18 client owns its timeouts and
redirects, and a client that follows redirects would send your API key to the new host.

Proxy settings and the CA store come from the HTTP client; to change them, pass your own `httpClient`. The conformance
proxy case showed that every client the SDK builds or takes sends `CONNECT` to the proxy named by `HTTPS_PROXY`: Guzzle
reads it when its client is created, and Symfony reads `HTTPS_PROXY` or `https_proxy` from `$_SERVER`. Guzzle on curl
and Symfony's curl client trust libcurl's CA store; Guzzle's stream handler and Symfony's native client use PHP's
`openssl.cafile` and `openssl.capath`.

The SDK limits the wait for the response headers and the gap between body bytes, per request, as the client allows:

| Client | Connect | Wait for headers | Gap in the body | Total (`deadline`) |
|---|---|---|---|---|
| Guzzle on curl | `connect_timeout` | curl's low-speed limit, and on Guzzle 8 the `progress` option | the same low-speed limit | `timeout` |
| Guzzle 7 on its stream handler | `timeout` | `timeout`, an inactivity limit | `read_timeout` | none |
| Guzzle 8 on its stream handler | `read_timeout` | `read_timeout` | `read_timeout` | `timeout` |
| Symfony, curl or native | `timeout` | `timeout`, an inactivity limit | `timeout` | `max_duration` |

Symfony's curl client resends a `GET` itself, up to twice, when the connection resets before any response bytes
arrive. The SDK doesn't see those resends, so a call's `attempts` counts only its own, and the API sees extra
requests. With only Symfony installed, this is the client the SDK builds, so one call can send up to 9 requests
(3 attempts, 3 sends each) against the limit of 200 requests per 5 minutes. Keyed `POST` requests are never resent that
way. Guzzle and Symfony's native client don't do it.

Not every HTTP client PHP uses can limit the wait for response headers on its own, so `requestTimeout` is the longest
wait for the next bytes from the API until the headers arrive, and the body inactivity limit is the longest gap after
them. An injected Guzzle 7 client on its stream handler has no limit on the wait for the headers except `deadline`, so
set `timeout` on the client you inject; on curl, and on Guzzle 8, it gets the SDK's limits. On curl a timeout that isn't
a whole number of seconds can stop the transfer up to half a second early.

To inject a client, turn redirects off in it:

<!-- snippet: custom_http_client -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use GuzzleHttp\Client;
use Symfony\Component\HttpClient\HttpClient;

// The SDK still sets the URL and the timeouts; turn redirects off in the client you inject.
$guzzle = new Client(['allow_redirects' => false]);
$client = AlsoAskedClient::fromEnv(httpClient: $guzzle);
echo "Credits: {$client->getAccount()->credits}\n";

$symfony = HttpClient::create(['max_redirects' => 0]);
$client = AlsoAskedClient::fromEnv(httpClient: $symfony);
echo "Credits: {$client->getAccount()->credits}\n";
```

## Verifying a release

Packagist installs from the Git tag. Check GitHub's attestation of the tag and its commit with
`gh release verify vX.Y.Z -R AlsoAsked/also-asked-php`, and compare that commit with `source.reference` for this
package in your `composer.lock`.

## Support policy

Version 2 targets the AlsoAsked API v1.1; the changelog check on 2026-12-07 was of the API changes since v1.1 for the
endpoints, fields and webhooks this SDK major uses. Only the latest major version gets fixes. Dropping a PHP version
that has reached its end of life is a minor release; PHP 8.3 is dropped after 2027-12-31. Semantic versioning applies
from 2.0.0: any intentional change of behaviour is a new major. A public name is deprecated only in a minor release,
with `@deprecated`, a `trigger_error()` with `E_USER_DEPRECATED` and a Deprecated entry in the CHANGELOG that names the
replacement, and it is removed only in a later major, at least six months after the deprecation. Report security
problems as [SECURITY.md](SECURITY.md) describes.

## Links

- [API reference](https://developers.alsoasked.com) and its [`llms.txt`](https://developers.alsoasked.com/llms.txt)
- This repository's [`llms.txt`](https://github.com/AlsoAsked/also-asked-php/blob/main/llms.txt)
- [Examples](https://github.com/AlsoAsked/also-asked-php/tree/main/examples)
- [CHANGELOG.md](CHANGELOG.md), and [UPGRADE.md](UPGRADE.md) for moving from version 1
