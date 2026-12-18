# Changelog

All notable changes to this package are documented in this file. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this package follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [3.0.2] - 2026-12-18

### Changed

- Built against contract-v7.0.7, whose only change is to the options tables of the developer docs. The SDK's
  behaviour is the same as in 3.0.1.

## [3.0.1] - 2026-12-18

### Fixed

- The Laravel webhook example no longer says the event ID can be null.

## [3.0.0] - 2026-12-17

### Added

- A `logger` option on the client and `fromEnv()`, taking a PSR-3 `LoggerInterface` or a callable. It logs one debug
  message per attempt, retry or response, without keys, bodies or full headers.
- Per-call `requestTimeout`, `maxRetries` and `maxRetryWait` overrides on every operation.

### Changed

- **Breaking:** `requestTimeout` now defaults to 130 seconds for every operation (it was 30 seconds except for a
  synchronous one-term `performSearch()`) and covers the whole attempt: connect, headers and body. Under the defaults a
  call can now block for about 6.8 minutes, up from about 2.5.
- **Breaking:** When the deadline cuts short the wait after a `429`, the call raises `ApiTimeoutException` instead of
  `RateLimitException`.
- **Breaking:** Webhook bodies created through API v1 are rejected with `WebhookMalformedBodyException`.
  `WebhookFormat::V1` is removed, and `WebhookEvent::$eventId` is always a string.
- **Breaking:** A base URL whose last path segment is `/v1` is refused.
- **Breaking:** An API key or `userAgentSuffix` that isn't printable ASCII is a `ConfigurationException`.
- With a PSR-18 client other than Guzzle or Symfony, whose timeout the SDK can't see, `performSearch()` starts the
  search asynchronously and polls for it.
- The package now requires `guzzlehttp/guzzle` 7.8 or later (or 8), so `composer require` alone gives a working
  client. It also requires `psr/log` 2 or 3 and `ext-filter`.
- Response fields are read more strictly: a float or out-of-range number in an integer field, or a timestamp that
  isn't RFC 3339 with an offset, reads as missing instead of being rounded, clamped or guessed.
- Guzzle or Symfony now decodes compressed responses instead of the SDK.
- `Retry-After` and `Date` accept all three HTTP date formats.
- An exception from `performSearch()` after the search was created is no longer retryable. Its message says to call
  `waitForSearch()` instead, so you don't pay for a second search.
- A retried `deleteSearch()` that gets `not_found` no longer sends a confirming `GET` before succeeding.
- A poll that keeps getting `429` without `Retry-After` now backs off up to 8 seconds instead of retrying about
  every second.
- `startSearch()` is no longer cut off by the 20-minute default `waitTimeout`, and `waitTimeout` no longer cuts short
  the first request of `waitForSearch()`.
- `WebhookSigner::sampleBody()` returns a live event instead of a sandbox one.
- The examples handle unknown outcomes and long waits the way a real program needs to, and the Laravel webhook route
  is `/api/alsoasked/webhook`.

### Removed

- **Breaking:** `AlsoAskedClient::close()`; the client owns no connection.
- **Breaking:** `Search::isDeleted()` and `SearchSummary::isDeleted()`; use the `deleted` field.

### Fixed

- Every `429` is a `RateLimitException`.
- `Webhooks::verify()` checks the timestamp before the signature, so an expired delivery is reported as outside the
  tolerance, and its message no longer calls the request authentic.
- A poll that fails after a retried `POST` raises its own error with the search ID, not
  `SearchOutcomeUnknownException`.
- `waitForSearch()` with a `waitTimeout` of `0` checks the search once instead of failing without a request.
- A call whose `deadline` has already passed says in its message that no request was sent.
- Exceptions after a lost response keep the Ray ID, credits, rate limit and `Retry-After` of the last response.
- Unusable headers, timestamps and `Retry-After` values read as missing instead of being misread.
- The Guzzle transport no longer mistakes a slow response for an inactive body.
- A Symfony timeout during the response body raises `ApiTimeoutException`.
- `MethodNotAllowedException::$statusCode` carries the real status instead of always `405`.
- A PSR-17 factory failure is a `ConfigurationException` and is no longer retried.

### Security

- The API key and webhook signing key never appear in SDK-generated messages, logs, dumps, serialised forms or
  transport causes, and request header displays redact `X-Api-Key`.

## [2.0.1] - 2026-12-12

### Fixed

- An exception for a call whose last attempt got no response now includes the last request ID in `requestId`.
- The README and Laravel example now skip the `TrimStrings` and `ConvertEmptyStringsToNull` middleware for the
  webhook route, which Laravel 13 otherwise answers with `413` for large searches.
- The custom HTTP client example's comment about redirects is corrected.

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

[Unreleased]: https://github.com/AlsoAsked/also-asked-php/compare/v3.0.1...HEAD
[3.0.1]: https://github.com/AlsoAsked/also-asked-php/compare/v3.0.0...v3.0.1
[3.0.0]: https://github.com/AlsoAsked/also-asked-php/compare/v2.0.1...v3.0.0
[2.0.1]: https://github.com/AlsoAsked/also-asked-php/compare/v2.0.0...v2.0.1
[2.0.0]: https://github.com/AlsoAsked/also-asked-php/compare/v1.1.0...v2.0.0
[1.1.0]: https://github.com/AlsoAsked/also-asked-php/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/AlsoAsked/also-asked-php/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/AlsoAsked/also-asked-php/releases/tag/v1.0.0
