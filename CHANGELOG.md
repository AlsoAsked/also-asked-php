# Changelog

All notable changes to this package are documented in this file. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this package follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [3.0.0] - 2026-12-17

### Added

- Every operation takes per-call `requestTimeout`, `maxRetries` and `maxRetryWait` overrides for that call, its
  retries and its polls.
- Guzzle 7.8 or later (or Guzzle 8) is installed with the SDK, so a bare `composer require` gives a working client.
- `psr/log` 2 or 3 (`^2.0 || ^3.0`) is required for the `logger` option.
- The `logger` option on the client and `fromEnv()` takes a PSR-3 `LoggerInterface` or a callable and logs one
  diagnostic per request attempt, retry or response at debug level, without keys, bodies or full headers.

### Changed

- **Breaking:** `requestTimeout` is a total per-attempt timeout covering connect, headers and body, and defaults to
  130 seconds for every operation; it replaces the 30-second default for non-synchronous requests. The body
  inactivity limit applies only after the response headers arrive.
- **Breaking:** `performSearch()` sends its first search POST with `async: true` through a PSR-18 client other than
  Guzzle or Symfony, whose timeout the SDK can't see.
- **Breaking:** webhook bodies created through API v1 are refused with `WebhookMalformedBodyException`;
  `WebhookFormat::V1` is removed and `WebhookEvent::$eventId` is always a string.
- **Breaking:** webhook out-of-window messages and enum docs no longer call the request authentic, because the
  timestamp tolerance is checked before the signature.
- **Breaking:** a `Retry-After` in seconds that overflows PHP's integer range is unparsable.
- **Breaking:** a base URL whose last path segment is `/v1` is refused, and edge-case base URLs follow PHP's standard
  URL parser.
- JSON numbers and timestamps now use PHP's standard JSON decoder and date parser, so large or unusual values decode
  as missing and large JSON responses parse much faster.
- Guzzle or Symfony now negotiates and decodes compressed responses; the SDK no longer decodes gzip itself.
- An exception from `performSearch()` after the search was created is no longer retryable. Its message says to call
  `waitForSearch()` instead, so you don't pay for a second search.
- `Retry-After` and `Date` accept IMF-fixdate, RFC 850 and asctime; unusable headers are treated as missing.
- A deadline or bound raises `SearchWaitTimeoutException` while waiting on a known search,
  `SearchOutcomeUnknownException` after an ambiguous POST and `ApiTimeoutException` otherwise; jitter draw order is no
  longer pinned.
- An API key or `userAgentSuffix` that isn't printable ASCII is a `ConfigurationException`.
- `startSearch()` is no longer cut off by the 20-minute default `waitTimeout`, and `waitTimeout` no longer cuts the
  first `GET` of `waitForSearch()`.
- `WebhookSigner::sampleBody()` now returns a live event. Replace `"environment":"live"` in it for a sandbox one.
- The examples now handle unknown outcomes and long waits the way a real program needs to, and the Laravel webhook
  route is `/api/alsoasked/webhook`.

### Removed

- **Breaking:** `AlsoAskedClient::close()`; the client owns no connection.
- **Breaking:** `Search::isDeleted()` and `SearchSummary::isDeleted()`; use the `deleted` field, which the API still
  returns.

### Security

- The API key and webhook signing key never appear in SDK-generated messages, logs, dumps, serialised forms or
  transport causes; request header displays redact `X-Api-Key`.

### Fixed

- A poll that keeps getting `429` now backs off up to 8 seconds instead of retrying about every second.
- A response field of the wrong type decodes as missing instead of failing the whole response.
- Every `429` is a `RateLimitException`, and a status of 600 or above is no longer retried as a server error.
- A poll that fails after a retried `POST` raises its own error with the search ID, not
  `SearchOutcomeUnknownException`.
- `deleteSearch()` treats a typed `not_found` after a lost response or 5xx as success, with no confirming `GET`.
- `waitForSearch()` with a `waitTimeout` of `0` now checks the search once instead of failing without a request.
- A call whose `deadline` has already passed sends nothing and says so in its error message.
- Exceptions after a lost response keep the Ray ID, credits, rate limit and `Retry-After` of the last response.
- Ray IDs from Cloudflare error bodies are recorded when the `CF-Ray` header is missing.
- Late sleeps during `409` conflicts and `429`s raise the right exception and never send an extra `POST`.
- `Webhooks::verify()` rejects webhook bodies created through API v1 with `WebhookMalformedBodyException` naming API
  v1.
- `Webhooks::verify()` checks the timestamp tolerance before the signature, so an expired request is reported as
  outside the tolerance even when its signature doesn't match.
- Unusable headers, timestamps and `Retry-After` values are treated as missing instead of misread.
- The Guzzle transport no longer mistakes a slow response for an inactive body.
- A Symfony attempt timeout expiring during the response body now raises `ApiTimeoutException`; the README documents
  that Guzzle's stream handler can overrun a total timeout by up to one body inactivity gap.
- `MethodNotAllowedException::$statusCode` carries the real status instead of always `405`.
- A PSR-17 factory failure is a `ConfigurationException` instead of a raw exception that was retried.
- Large JSON bodies with many escaped strings parse reliably.
- A body that still carries a content encoding the SDK can't decode is an `UnexpectedResponseException` naming the
  encoding, and an empty compressed body stays empty.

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

[Unreleased]: https://github.com/AlsoAsked/also-asked-php/compare/v2.0.1...HEAD
[1.1.0]: https://github.com/AlsoAsked/also-asked-php/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/AlsoAsked/also-asked-php/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/AlsoAsked/also-asked-php/releases/tag/v1.0.0
