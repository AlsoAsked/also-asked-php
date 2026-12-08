# AlsoAsked PHP SDK

Package `alsoasked/also-asked-php`, import `AlsoAsked\Api\AlsoAskedClient`

This is a pre-release; names may change before 1.0.0 (for this package, before 2.0.0). Version 2 is a hand-written SDK
for the AlsoAsked API v1.1. Version 1 targets API v1, is no longer maintained, and lives on the
[`1.x` branch](https://github.com/AlsoAsked/also-asked-php/tree/1.x).

## Install

```sh
composer require alsoasked/also-asked-php guzzlehttp/guzzle
```

Needs PHP 8.3 or later and an HTTP client: Guzzle, or `symfony/http-client` with `nyholm/psr7`.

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
| `maxRetryWait` | 60 | The longest 429 `Retry-After` to sleep before a retry; 0 throws at once. |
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
same terms in the same order. A repeat within 24 hours returns the search the key created, without charging again.

## Queue jobs

Store the idempotency key with the job, so a redelivered job or a re-run gets the search it already paid for. See the
Laravel job in [`examples/jobs/laravel_job.php`](examples/jobs/laravel_job.php) and the Symfony Messenger handler in
[`examples/jobs/symfony_messenger.php`](examples/jobs/symfony_messenger.php).

## Webhooks

Verify a webhook request inside the request handler, then queue the search ID. In Laravel, put the route in
`routes/api.php`, which has no CSRF check:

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

// routes/api.php has no CSRF check. A body over PHP's post_max_size gets a 413 from Laravel's ValidatePostSize, so
// raise post_max_size (php.ini or the FPM pool) above your largest searches.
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
    // A v1 body has no environment: accept it only for a search this app made.
    if ($event->environment === null && !Cache::has("alsoasked:search:{$event->search->id}")) {
        return response()->noContent();
    }

    // Queue the search ID, never the raw request; the job branches on the search's status.
    ProcessFinishedSearch::dispatch($event->search->id, $event->eventId);

    return response()->noContent();
});
```

The signing key comes from `ALSOASKED_WEBHOOK_SIGNING_KEY` through `config/services.php`. Handlers for other
frameworks are in [`examples/webhooks/`](examples/webhooks/):

| Framework | Raw body | Body size limit |
|---|---|---|
| [Laravel](examples/webhooks/laravel/) | `$request->getContent()` | `ValidatePostSize` answers 413 above PHP's `post_max_size`; raise `post_max_size`. |
| [Symfony](examples/webhooks/symfony/) | `$request->getContent()` | None in Symfony; PHP's `memory_limit` and your web server's limit apply (nginx `client_max_body_size`). |

Delivery facts:

- AlsoAsked waits 30 seconds in total for each delivery, so receive, verify and answer within that time. For very
  large searches, set `notifyWebhooks: false` and poll instead.
- Answer with an empty or tiny body: a response body over 1 MiB fails the delivery.
- Redirects aren't followed, and HTTPS endpoints need a valid certificate from a public CA.
- There are up to 10 attempts over about 45 minutes. Each retry has a new timestamp and signature and the same event
  ID, so deduplicate on `$event->eventId` and branch on `$event->search->status`.
- Never queue the raw request to verify later: a queue that lags more than 5 minutes fails the timestamp check after
  your 2xx has stopped the retries.

## Rate limits

The API allows 200 requests per rolling 5 minutes per API key and per IP address, and every request counts, retries
and polls included. `meta->rateLimit` on each response says what is left. A `RateLimitException` carries `retryAfter`
in seconds. In serverless or other short-lived handlers, set `maxRetryWait: 0`, bound each call with the `deadline`
argument, and prefer `startSearch()` plus a webhook to `performSearch()`.

## Large bodies

A search of 1,000 terms is about 67 MB at depth 2 and about 250 MB at depth 3. Decoding needs several times the body
size in memory. Decoding a generated 1,000-term depth-3 body of 45 MB peaked at about 130 MB, with the body itself in
memory, taking under a second (`tools/memory-budget.php`). Set `memory_limit` to about three times the largest body
you expect, so about 750 MB for a 250 MB search, or use `notifyWebhooks: false` and read the search in smaller parts.

## Blocking times

The worst case under the defaults, to the last response headers:

| Operation | Worst case |
|---|---|
| `getAccount()`, `listSearches()`, `getSearch()`, `deleteSearch()` | about 2.5 minutes |
| `startSearch()` | about 2.8 minutes |
| `performSearch()` with one term, the POST | about 4.2 minutes |
| `performSearch()` and `waitForSearch()`, the whole call | 20 minutes (`waitTimeout`) |

Reading a large body adds time that only the body inactivity limit bounds, per gap. The `deadline` argument (seconds
from now, or a point in time) is the only total bound of a call.

## Network

The SDK never follows redirects. With no `httpClient`, it builds Guzzle when installed, otherwise Symfony
HttpClient, and sets timeouts and no-redirect on each request. Proxy settings and the CA store come from the HTTP
client; to change them, pass your own `httpClient`. Any other PSR-18 client owns its timeouts and redirects, and a
client that follows redirects would send your API key to the new host.

Symfony's curl client resends a `GET` itself, up to twice, when the connection resets before any response bytes
arrive. The SDK doesn't see those resends, so a call's `attempts` counts only its own, and the API sees extra
requests. Keyed `POST` requests are never resent that way. Guzzle and Symfony's native client don't do it.

Not every HTTP client PHP uses can limit the wait for response headers on its own, so `requestTimeout` is the longest
wait for the next bytes from the API until the headers arrive, and the body inactivity limit is the longest gap after
them. An injected Guzzle 7 client, on the curl or the stream handler, has no limit on the wait for the headers except
`deadline`; an injected Guzzle 8 client gets the SDK's.

## Verifying a release

Packagist installs from the Git tag. Check GitHub's attestation of the tag and its commit with
`gh release verify vX.Y.Z -R AlsoAsked/also-asked-php`, and compare that commit with `source.reference` for this
package in your `composer.lock`.

## Support policy

Version 2 targets the AlsoAsked API v1.1. Only the latest major version gets fixes. Dropping a PHP version that has
reached its end of life is a minor release; PHP 8.3 is dropped after 2027-12-31. Report security problems as
[SECURITY.md](SECURITY.md) describes.

## Links

- [API reference](https://developers.alsoasked.com) and its [`llms.txt`](https://developers.alsoasked.com/llms.txt)
- [Examples](examples/)
- [CHANGELOG.md](CHANGELOG.md), and [UPGRADE.md](UPGRADE.md) for moving from version 1
