# AlsoAsked PHP SDK

[![Packagist version](https://img.shields.io/packagist/v/alsoasked/also-asked-php)](https://packagist.org/packages/alsoasked/also-asked-php)
[![Licence](https://img.shields.io/packagist/l/alsoasked/also-asked-php)](LICENSE)

The official PHP client for the [AlsoAsked API](https://developers.alsoasked.com). Give it a list of terms and get back
the People Also Ask questions for each one, as a tree of typed objects.

> Moving from version 1 or 2? See [UPGRADE.md](UPGRADE.md).

## Install

```sh
composer require alsoasked/also-asked-php
```

Requires PHP 8.3 or later. Guzzle comes with the SDK; pass your own Guzzle, Symfony or PSR-18 client as `httpClient`
if you prefer another stack.

## Quick start

Create an API key at <https://alsoasked.com/developer/keys> and set it as `ALSOASKED_API_KEY`. Start with a sandbox
key (`aa-sandbox-...`): any account can create one, and the sandbox API returns test results and uses separate sandbox
credits. A live key (`aa-live-...`) calls the live API, which needs a Pro plan.

<!-- snippet: quickstart -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\SearchOptions;

$client = AlsoAskedClient::fromEnv();
$search = $client->performSearch(['how to brew coffee'], new SearchOptions(language: 'en', region: 'gb'));

foreach ($search->queries as $query) {
    echo $query->term, "\n";
    if (!$query->isSuccess()) {
        echo "  status: {$query->status->value}\n";
    }
    foreach ($query->resultsDepthFirst() as $result) {
        echo "  {$result->question}\n";
    }
}
echo 'Credits left: ', $search->meta->credits ?? 'unknown', "\n";
```

Three things to know before you build on this:

- **`performSearch()` waits for the results**, typically 15 to 30 seconds. In a web request, use `startSearch()` and a
  [webhook](#webhooks) instead.
- **Every term has its own status.** A search with the status `success` can still hold a term with `no_results` or
  `error`, so check `$query->isSuccess()`.
- **Results are a tree.** Each question has the questions that appeared under it:

```text
Search          id, status, depth, language, region, createdAt
├─ meta         requestId, credits, rateLimit
└─ queries[]    one Query per term: term, status
   └─ results[]     Result: question, answerExcerpt, answerHref, answerPageTitle, aiOverview, position
      └─ results[]  the child questions, down to the search's depth
```

`resultsDepthFirst()` on a search, query or result walks the whole tree in one loop.

## What the client does

| Call | What it does |
|---|---|
| `performSearch($terms, $options)` | Perform a search and wait until it is complete. Costs credits. |
| `startSearch($terms, $options)` | Start a search and return at once. Costs credits. |
| `waitForSearch($searchId)` | Wait for a search you started, polling until it is complete. |
| `getSearch($searchId)` | Get a search and its results, in whatever state it is. |
| `listSearches(page:, count:)` | Get one page of the search history, newest first. |
| `iterateSearches()` | Loop over the whole search history. |
| `deleteSearch($searchId)` | Delete a search from the search history. |
| `getAccount()` | Get the account, its plan and the credits left. |
| `Webhooks::verify($rawBody, $headers, $signingKey)` | Check a webhook request is from AlsoAsked and read its event. |

Every method has a doc comment with an example and every property is documented, so your editor (or your coding
assistant) shows the details where you need them.

## Search options

<!-- snippet: search_options -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Language;
use AlsoAsked\Api\Enum\Region;
use AlsoAsked\Api\SearchOptions;

$client = AlsoAskedClient::fromEnv();
$search = $client->performSearch(
    ['When to plant out broad beans?', 'How to grow broad beans?'],
    new SearchOptions(language: Language::En, region: Region::Gb, depth: 3),
);
echo "Search {$search->id}: {$search->status?->value}\n";
```

| Option | API default | What it does |
|---|---|---|
| `language`, `region` | `en`, `us` | Use the `Language` and `Region` cases: the codes are the API's own and case-sensitive. |
| `depth` | 2 | Levels of child questions, 1 to 3. |
| `fresh` | `false` | Fetch new results even when the API has stored results for a term. |
| `coordinates` | none | A `Coordinates(latitude:, longitude:)` to search from. |
| `notifyWebhooks` | `true` | Send webhook events for this search. |
| `idempotencyKey` | generated | See [Retrying without paying twice](#retrying-without-paying-twice). |

A term costs one credit at depth 1 or 2 and four at depth 3. Terms the API already has stored results for are free,
unless you pass `fresh: true`.

## Start now, collect later

`startSearch()` returns as soon as the search exists. Collect the results from a webhook, or wait for them yourself:

<!-- snippet: start_and_wait -->
```php
use AlsoAsked\Api\AlsoAskedClient;

$client = AlsoAskedClient::fromEnv();
$pending = $client->startSearch(['When to plant out broad beans?']);
echo "Started {$pending->id}\n";

$search = $client->waitForSearch($pending->id, waitTimeout: 120);
echo "{$search->id}: {$search->status?->value}\n";
```

## Webhooks

`Webhooks::verify()` verifies the signature and the timestamp, then returns the event with its search. In Laravel:

<!-- snippet: webhook_laravel -->
```php
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception as AlsoAsked;
use AlsoAsked\Api\Webhooks;
use App\Jobs\ProcessFinishedSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

Route::post('/alsoasked/webhook', static function (Request $request): Response {
    try {
        $event = Webhooks::verify(
            $request->getContent(),
            $request->headers->all(),
            config()->string('services.alsoasked.webhook_signing_key'),
        );
    } catch (AlsoAsked\WebhookVerificationException) {
        // Not from AlsoAsked, or too old.
        return response()->noContent(401);
    } catch (AlsoAsked\WebhookMalformedBodyException $e) {
        // Verified but unusable: a retry would send the same body, so answer 2xx.
        Log::warning('AlsoAsked webhook body could not be read', ['error' => $e->getMessage()]);

        return response()->noContent();
    }

    // One signing key signs live and sandbox events: ignore the other environment's.
    $expected = app()->isProduction() ? Environment::Live : Environment::Sandbox;
    if ($event->environment !== null && !$event->environment->is($expected)) {
        return response()->noContent();
    }
    // Queue the search ID, never the raw request; the job branches on the search's status.
    ProcessFinishedSearch::dispatch($event->search->id, $event->eventId);

    return response()->noContent();
});
```

- The signing key is `ALSOASKED_WEBHOOK_SIGNING_KEY`, read here through `config/services.php`.
- Pass the raw body, verify inside the request handler, answer with a 2xx within 30 seconds, and do the work in a
  queued job.
- Events can arrive when a search is created, when it starts and when it finishes, and one can be delivered more than
  once. Deduplicate on `$event->eventId`, and let the job check `isComplete()` on the search it fetches.
- One signing key signs live and sandbox events, so the handler ignores the events of the other environment.
- An event carries the whole search, so a large search is a large request: about 250 MB for 1,000 terms at depth 3.
  Raise the body limits in front of your handler (nginx's `client_max_body_size` is 1 MB by default) and
  `memory_limit` to about three times your largest search, or pass `notifyWebhooks: false` for large searches and
  collect them with `getSearch()`.
- In Laravel, put the route in `routes/api.php` so CSRF protection doesn't reject it, raise `post_max_size`
  (8 MB by default), and skip `TrimStrings` and `ConvertEmptyStringsToNull` for the route as
  [`bootstrap/app.php`](https://github.com/AlsoAsked/also-asked-php/blob/main/examples/webhooks/laravel/bootstrap/app.php)
  does.

Complete handlers for [Laravel](https://github.com/AlsoAsked/also-asked-php/tree/main/examples/webhooks/laravel) and
[Symfony](https://github.com/AlsoAsked/also-asked-php/tree/main/examples/webhooks/symfony) are in the examples.

## Errors

Everything the SDK throws extends `AlsoAskedException`. Catch the cases you handle differently, then the base class:

<!-- snippet: catch_errors -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception as AlsoAsked;

$client = AlsoAskedClient::fromEnv();

try {
    $search = $client->performSearch(['how to make cold brew']);
    echo "Search {$search->id} is complete\n";
} catch (AlsoAsked\InsufficientCreditsException) {
    echo "Out of credits\n";
} catch (AlsoAsked\RateLimitException $e) {
    echo "Rate limited; retry after {$e->retryAfter} seconds\n";
} catch (AlsoAsked\ValidationException $e) {
    foreach ($e->fieldErrors as $fieldError) {
        echo "{$fieldError->field}: {$fieldError->message}\n";
    }
} catch (AlsoAsked\AlsoAskedException $e) {
    echo $e->getMessage(), ' (request ID ', $e->requestId ?? 'none', ")\n";
}
```

Import the namespace under an alias, as above: names such as `ValidationException` and `AuthenticationException` also
exist in Laravel and Symfony.

| Exception | When |
|---|---|
| `ApiException` | The API answered with an error; `statusCode` has the HTTP status. Its subclasses include `AuthenticationException`, `InsufficientPlanException`, `InsufficientCreditsException`, `ValidationException`, `NotFoundException`, `RateLimitException` and `ServerException`. |
| `ApiConnectionException`, `ApiTimeoutException` | No response arrived. |
| `SearchOutcomeUnknownException` | A search was sent but no answer came back, so it may exist. See the next section. |
| `SearchWaitTimeoutException` | The search is still running. Carry on with `waitForSearch($e->searchId)`. |
| `ConfigurationException`, `InvalidArgumentException` | The key, an option or an argument is wrong; nothing was sent. |

The SDK retries connection failures, 5xx responses and short rate-limit waits twice by default. Every exception has
`retryable` and, for support, `requestId`. When `performSearch()` fails while it waits for a search it has already
created, the exception has `retryable` false and carries `searchId`: call `waitForSearch($e->searchId)` instead of
performing the search again.

## Retrying without paying twice

A search costs credits, so never send one twice by accident. Create an idempotency key, keep it with the work (the
queue job, the database row), and pass it every time that work runs:

<!-- snippet: idempotency_key -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\SearchOptions;

$client = AlsoAskedClient::fromEnv();
$terms = ['When to plant out broad beans?'];

// Once, when you create the job. Store it with the job.
$key = $client->newIdempotencyKey();

// Each time the job runs. A repeat returns the search the key created and doesn't charge again.
$search = $client->performSearch($terms, new SearchOptions(idempotencyKey: $key));
echo "Search {$search->id}: {$search->status?->value}\n";
```

A key works for 24 hours, and the terms (in the same order) and the options must be the same each time. If you didn't
pass a key and get a `SearchOutcomeUnknownException`, the exception has the key the SDK generated: send the same search
again with `$e->idempotencyKey` rather than starting a new one.

The examples have a [safe resend](https://github.com/AlsoAsked/also-asked-php/blob/main/examples/core/safe_resend.php),
a [Laravel job](https://github.com/AlsoAsked/also-asked-php/blob/main/examples/jobs/laravel_job.php) and a
[Symfony Messenger handler](https://github.com/AlsoAsked/also-asked-php/blob/main/examples/jobs/symfony_messenger.php).

## Configuration

`fromEnv()` takes these as named arguments, and so does `new AlsoAskedClient($apiKey, ...)`. Durations are in seconds.

<!-- snippet: configuration -->
```php
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;

// maxRetries: 0 turns the automatic retries off, for example in a test; the default is 2.
$client = AlsoAskedClient::fromEnv(environment: Environment::Sandbox, maxRetries: 0);
echo "Credits: {$client->getAccount()->credits}\n";
```

| Option | Default | What it does |
|---|---|---|
| `environment` | from the key | Insist on `Environment::Sandbox` or `Environment::Live`; a key for the other one throws. Use it in tests. |
| `requestTimeout` | 130 | Total per attempt, including the response body, for every operation; maps to the HTTP stack's native timeout where it has one. |
| `maxRetries` | 2 | Automatic retries. 0 turns them off. |
| `maxRetryWait` | 60 | The longest rate-limit wait the SDK sleeps through before it throws instead. |
| `httpClient` | Guzzle | Your own Guzzle, Symfony or PSR-18 client. The SDK turns redirects off per request for Guzzle and Symfony; for any other PSR-18 client, turn redirects off in it, or a redirect would send your API key to another host. |
| `baseUrl` | from the key | Another server, such as a mock. `fromEnv()` also reads `ALSOASKED_BASE_URL`. |
| `userAgentSuffix` | none | Text added to the `User-Agent` header. |
| `logger` | none | A PSR-3 `LoggerInterface` or a callable; receives one debug diagnostic per request attempt, retry or response. Its messages never include the API key, request or response bodies, or full headers, and its exceptions are caught and dropped. |

Every method that calls the API also takes `deadline:`, a number of seconds or a point in time that bounds the whole
call, retries included. For `iterateSearches()`, a number of seconds bounds each page request and a point in time
bounds the whole walk. `performSearch()` and `waitForSearch()` take `waitTimeout:`, 20 minutes by default. Every
operation also takes `requestTimeout:`, `maxRetries:` and `maxRetryWait:` to override those client options for that
call, its retries and its polls.

`requestTimeout` bounds each whole attempt, including the response body, and defaults to 130 seconds for every
operation. The SDK passes it to Guzzle or Symfony as the per-attempt timeout and enforces the same total while reading
the body, except that Guzzle's stream handler (used by a default-constructed injected client) can overrun a total
timeout by up to one body inactivity gap (30 seconds by default). A 30-second body inactivity limit applies only
after the response headers arrive, to gaps between body bytes. A `deadline`, `waitTimeout` or per-call limit caps an
attempt further. A PSR-18 client other than Guzzle or Symfony owns its timeout, which the SDK can't see, so
`performSearch()` sends its first `POST /search` with `async: true` through such a client.

Error fields and messages carry server-supplied text and headers as received. The API key and webhook signing key never
appear in the SDK's own message wording, logs, dumps, serialised forms or transport causes.

### Network

Proxy and CA trust come from the HTTP stack's defaults; pass your own `httpClient` to change either.

## Testing

Use a sandbox key and `environment: Environment::Sandbox`, so a test can never spend live credits. To test without the
network, pass a mock HTTP client as `httpClient`. To test your webhook handler, `Testing\WebhookSigner` signs a sample
body the way AlsoAsked does:

<!-- snippet: sign_webhook -->
```php
use AlsoAsked\Api\Testing\WebhookSigner;
use AlsoAsked\Api\Webhooks;

$body = WebhookSigner::sampleBody();
$headers = WebhookSigner::sign($body, 'a-test-signing-key');

$event = Webhooks::verify($body, $headers, 'a-test-signing-key');
echo "Event {$event->eventId} for search {$event->search->id}\n";
```

[`examples/testing_example.php`](https://github.com/AlsoAsked/also-asked-php/blob/main/examples/testing_example.php)
shows both.

## More

- [API documentation](https://developers.alsoasked.com): the endpoints, webhooks, rate limits and credits in full
- [Examples](https://github.com/AlsoAsked/also-asked-php/tree/main/examples): every call, plus Laravel, Symfony, queue
  jobs, serverless and bulk searches
- [CHANGELOG.md](CHANGELOG.md), and [UPGRADE.md](UPGRADE.md) for moving from an earlier version
- Bugs and feature requests: [open an issue](https://github.com/AlsoAsked/also-asked-php/issues). Help with your
  account: [alsoasked.com/contact](https://alsoasked.com/contact)
- [SECURITY.md](SECURITY.md): reporting a security problem, the supported versions and verifying a release

This package follows semantic versioning and targets API v1.1. Only the latest major version gets fixes. MIT licence.
