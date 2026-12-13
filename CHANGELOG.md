# Changelog

All notable changes to this package are documented in this file. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this package follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- The examples handle what a real program meets. The bulk search waits the default 20 minutes for each batch, keeps a
  batch that is still running and moves on, and sends a batch with an unknown outcome once more with the same key. The
  Lambda handler takes the caller's `Idempotency-Key` header, returns the key, and answers an unknown outcome with
  `503` so the caller sends the same request again. `performSearch()` no longer makes a key inline, which protected
  nothing. The Laravel example keeps Laravel's default `api/` prefix, so its webhook route is `/api/alsoasked/webhook`
  as in a new Laravel app.
- The conformance runner reports every webhook vector as `webhook-vector/<name>`, compares a construct error as it does
  a step's, runs the `marker-header` client and the checker vectors, passes `deadline` as a point in time, and keeps
  the arguments of its own frames out of the secret check, so the results check can name its job.

### Fixed

- An exception for a call whose last attempt got no response now carries the `rayId`, `credits`, `rateLimit` and
  `retryAfter` of the request's last response, as the contract says, instead of `null`: an `ApiTimeoutException` or
  `ApiConnectionException` after a `500` or a `429`, a `SearchOutcomeUnknownException` after a `500` then a lost
  response, and the timeout of a deadline or a wait that ends after an answered attempt. They come from that one
  response, so a field it lacks stays `null` even when an earlier response had it.
- A `SearchWaitTimeoutException` raised during a poll now carries that poll's metadata: none when no attempt of the poll
  got a response, instead of the previous poll's, whose request ID wasn't among the exception's `requestIds`.
- A poll that fails after a `POST` that was retried now raises its own error with the search ID, as the contract says,
  not a `SearchOutcomeUnknownException` that invites a resend of a search that exists. A poll's `429` no longer
  lengthens the backoff of a later `5xx`, and the `GET` that confirms a `deleteSearch()` retried through `404` follows
  the `GET` retry policy with its own `maxRetries`. A `deadline` given as a point in time keeps its fraction of a
  second at the size of a Unix time.
- A rate-limit or credits header beyond 2^53 - 1 (or a reset beyond the year 9999) now counts as missing, so the
  `rateLimit` or `credits` of the metadata is `null`, and a negative credits header does too. An API key or
  `userAgentSuffix` that isn't printable ASCII is a `ConfigurationException`, and the message of an unknown-endpoint
  error no longer adds a base URL hint to the API's own.
- `Webhooks::verify()` takes the first element of a signature or timestamp header that joins several values with a
  comma, and an authentic body whose `event_id` isn't a string is a `WebhookMalformedBodyException`.
- A call whose `429` sleep returns late, past the `waitTimeout` or `deadline` it didn't reach, now raises that `429`'s
  `RateLimitException` instead of an `ApiTimeoutException`.
- `waitForSearch()` with a `waitTimeout` of `0` now sends its one `GET` and returns the search if it is complete, or
  raises a `SearchWaitTimeoutException` with the last search, instead of raising without sending anything.

## [2.0.1] - 2026-12-12

### Fixed

- An exception for a call whose last attempt got no response, such as an `ApiTimeoutException` after a `500`, now
  carries the last request ID the call saw in `requestId`, as its doc comment said, instead of `null`.
- The README and the Laravel webhook example: from Laravel 13, the `TrimStrings` and `ConvertEmptyStringsToNull`
  middleware answer `413` when the keys of a JSON body add up to more than 20 MB, which a webhook for a search of a
  few hundred terms reaches. The example app skips both for the webhook route, and the README says to. The README no
  longer says that PHP refuses a body over `post_max_size`: only Laravel's `ValidatePostSize` does, and plain PHP
  still reads a JSON body over it.
- The comment of the custom HTTP client example: the SDK turns redirects off on each request it sends through Guzzle
  or Symfony.

## [2.0.0] - 2026-12-11

Version 2.0.0 replaces the generated version 1 client with a hand-written SDK for API v1.1. Version 1 stays on the
`1.x` branch. [UPGRADE.md](UPGRADE.md) maps version 1 to version 2.

### Added

- `AlsoAsked\Api\AlsoAskedClient`, with `getAccount`, `listSearches`, `getSearch`, `deleteSearch`, `performSearch`
  (which waits until the search is complete), `startSearch`, `waitForSearch` and `iterateSearches`, plus
  `newIdempotencyKey()`. It retries, waits and resends safely under the rules of the SDK contract, and a
  `SearchOutcomeUnknownException` carries the idempotency key to get the search without paying twice.
- Read-only models, the `Language` and `Region` enums, and value objects for statuses, so a value this SDK version
  doesn't know still reads.
- Exceptions that all extend `AlsoAskedException`, with messages that name the request ID or Ray ID. The API key
  never appears in a dump, a serialised form or an exception.
- `Webhooks::verify()` for version 1 and version 1.1 webhook bodies, and `Testing\WebhookSigner` to sign a test
  delivery.
- Transports for Guzzle 7 and 8, Symfony HttpClient and any PSR-18 client. Redirects are never followed.
- A README, `UPGRADE.md` and an `examples/` project for Laravel and Symfony.

### Changed

- **Breaking:** the package requires PHP 8.3 (version 1 said 7.4).
- **Breaking:** the SDK calls API v1.1, whose default `depth` is 2 where API v1 defaulted to 3. Pass `depth: 3` in
  `SearchOptions` to keep the old results; a depth of 3 costs four credits per term without stored results.
  Searches made through API v1 still deliver webhook events in the version 1 format, which `Webhooks::verify()` reads.
- `composer.json` requires only `ext-hash`, `ext-json` and the PSR-18, PSR-17 and PSR-7 interfaces, and suggests
  Guzzle, or Symfony HttpClient with `nyholm/psr7`.

### Removed

- **Breaking:** the version 1 client, `AlsoAsked\Api\Client`, with its generated models and normalisers.
  `Client::create()` throws a `LogicException` that points to `UPGRADE.md`.

## [1.1.0] - 2023-09-06

### Added

- Plan credits (`web_credits`) and pay-as-you-go credits (`api_credits`) in the account response
  ([7528ef3](https://github.com/AlsoAsked/also-asked-php/commit/7528ef3cb669530ea60b940eee688de798a62110)).

## [1.0.1] - 2023-08-24

### Fixed

- Update CHANGELOG.md
  ([179788c](https://github.com/AlsoAsked/also-asked-php/commit/179788c15b03c9240c255cb1af24ffaacc88999a)).

## [1.0.0] - 2023-08-24

### Added

- Initial release.

[Unreleased]: https://github.com/AlsoAsked/also-asked-php/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/AlsoAsked/also-asked-php/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/AlsoAsked/also-asked-php/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/AlsoAsked/also-asked-php/releases/tag/v1.0.0
