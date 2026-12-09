# Upgrading from version 1 to version 2

Version 2 is a new, hand-written SDK. It replaces the generated version 1 client and targets API v1.1. Version 1 stays
on the [`1.x` branch](https://github.com/AlsoAsked/also-asked-php/tree/1.x) and gets no more fixes.

## API version change

Version 1 of this package called API v1. Version 2 calls API v1.1, which differs in these ways:

- The default `depth` is 2, where API v1 defaulted to 3. To keep the old results, pass `depth: 3` in
  `SearchOptions`. A depth of 3 costs four credits per term without stored results.
- A search has one list of queries, and each query has a `status` of its own. A search with the status `success` can
  hold queries with the status `no_results` or `error`.
- Results are a tree: each result has a `position` and its child `results`.
- A webhook event has an event ID, a type and an environment. Searches made through API v1 still deliver webhook
  events in the version 1 format, so an old search can deliver a body with no event ID. `Webhooks::verify()` reads both
  and sets `format` to say which.

## Code changes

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

## Requirements

PHP 8.3 or later, and an HTTP client: Guzzle or `symfony/http-client`. A Symfony client you wrap as `Psr18Client` also
needs `nyholm/psr7` or `guzzlehttp/psr7`. Version 1's README said PHP 7.4, which version 2 no longer supports.
