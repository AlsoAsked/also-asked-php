# Upgrade guide

## Upgrading from version 2 to version 3

Version 3 keeps the hand-written client and API v1.1. It adds a logger and per-call options, and changes the
timeouts, response decoding and webhook formats below.

### Code changes

- **`close()` is gone.** `AlsoAskedClient` owns no connection, so remove any `$client->close()` call.
- **Logger:** the new `logger` option accepts a PSR-3 `Psr\Log\LoggerInterface` or a callable. It receives one
  diagnostic per request attempt, retry or response at debug level, never with keys, bodies or full headers. Logger
  exceptions are caught and dropped. Other values raise a `TypeError`.
- **Timeouts:** `requestTimeout` is a total per-attempt timeout including the response body and defaults to 130
  seconds for every operation; it was 30 seconds except for a synchronous one-term `performSearch()`. Under the
  defaults a call can now block for about 6.8 minutes, up from about 2.5, so check any request or job time limits.
  The 30-second body inactivity limit is unchanged. When the deadline cuts short the wait after a `429`, the call now
  raises `ApiTimeoutException` instead of `RateLimitException`. A PSR-18 client other
  than Guzzle or Symfony owns its timeout and the SDK can't see it, so `performSearch()` sends its first `POST /search`
  with `async: true` through such a client. Guzzle's stream handler (including the default-constructed client) can
  exceed a total timeout by up to one inactivity gap, at most 30 seconds.
- **Webhooks:** a body created through API v1 is refused with `WebhookMalformedBodyException`.
  `WebhookFormat::V1` is removed and `WebhookFormat` is v1.1 only; `WebhookEvent::$eventId` is always a string.
  Timestamp out-of-window messages and docs no longer call the request authentic, because tolerance is checked
  before the signature.
- **Decoding:** response fields are read more strictly. A float or out-of-range number in an integer field, or a
  timestamp that isn't RFC 3339 with an offset, reads as missing instead of being rounded, clamped or guessed. The
  HTTP stack negotiates and decodes compressed responses; the SDK no longer decodes gzip itself.
- **Base URLs:** a base URL whose last path segment is `v1` is now refused; use `/v1.1`.
- **Retries and waits:** per-call `requestTimeout`, `maxRetries` and `maxRetryWait` overrides are available on every
  operation. An error from `performSearch()` after the search was created is no longer retryable and says to call
  `waitForSearch()` instead. `startSearch()` is not cut off by `waitTimeout`, and `waitForSearch()` with a
  `waitTimeout` of 0 now reads the search once.
- **Models:** `Search::isDeleted()` and `SearchSummary::isDeleted()` are removed; use their `deleted` field.

### Requirements

PHP 8.3 or later. Guzzle 7.8 or later (or Guzzle 8) is installed with the SDK; pass your own Guzzle, Symfony
HttpClient or PSR-18 client as `httpClient` if you prefer another stack. `psr/log` is required for the logger
option; versions 2 and 3 (`^2.0 || ^3.0`) are supported.

## Upgrading from version 1 to version 2

Version 2 is a new, hand-written SDK. It replaces the generated version 1 client and targets API v1.1. Version 1 stays
on the [`1.x` branch](https://github.com/AlsoAsked/also-asked-php/tree/1.x) and gets no more fixes.

### API version change

Version 1 of this package called API v1. Version 2 calls API v1.1, which differs in these ways:

- The default `depth` is 2, where API v1 defaulted to 3. To keep the old results, pass `depth: 3` in
  `SearchOptions`. A depth of 3 costs four credits per term without stored results.
- A search has one list of queries, and each query has a `status` of its own. A search with the status `success` can
  hold queries with the status `no_results` or `error`.
- Results are a tree: each result has a `position` and its child `results`.
- A webhook event has an event ID, a type and an environment. A body created through API v1 has none of them;
  version 2 still reads it, with those fields `null`, and version 3 refuses it.

### Code changes

| Version 1 | Version 2 |
|---|---|
| `AlsoAsked\Api\Client::create(...)` | `new AlsoAsked\Api\AlsoAskedClient($apiKey)`, or `AlsoAskedClient::fromEnv()`. `Client::create()` now throws a `LogicException` that points here. |
| Generated models and the Jane normalisers | `AlsoAsked\Api\Model\*`, read-only objects with typed properties. |
| A search object passed to the client | `performSearch($terms, new SearchOptions(depth: 3))`, which waits until the search is complete. `startSearch()` returns at once. |
| Polling for a search yourself | `waitForSearch($searchId)`. |
| Status strings compared by hand | `$search->isComplete()`, `$query->isSuccess()` and `$search->status?->is(SearchStatus::Success)`. |
| Exceptions from the HTTP client | `AlsoAsked\Api\Exception\*`, all extending `AlsoAskedException`. |

A response property that holds a status, language or region is a small object with the raw `->value`, so a value this
SDK version doesn't know still reads. Compare with `is()`, not with `===` against an enum case.

Several exception class names also exist in Laravel, Symfony and Guzzle. Alias the namespace in code that catches them:

```php
use AlsoAsked\Api\Exception as AlsoAsked;

try {
    $search = $client->performSearch(['how to make cold brew']);
} catch (AlsoAsked\ValidationException $e) {
    // ...
}
```

### Requirements

PHP 8.3 or later, as above. Version 1's README said PHP 7.4, which version 2 and later no longer support.
