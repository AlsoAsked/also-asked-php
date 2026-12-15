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
- After `close()`, every call on the client, `newIdempotencyKey()` included, raises a `ConfigurationException` that
  says the client is closed, also when the client wraps an injected HTTP client.
- A custom base URL is checked as the contract says. One trailing slash is removed and the URL is never trimmed, so
  leading or trailing whitespace, a newline from an environment variable included, is a `ConfigurationException`. So
  is a last path segment of `v1`, an empty segment (`//`), user information, a query or a fragment (even an empty
  one), an empty or non-ASCII host and a port outside 1 to 65535. Plain `http` is allowed only to `localhost`, a
  four-part `127.x.y.z` address or `[::1]`.
- `startSearch()` is bounded only by its `deadline`, no longer also by the 20-minute default wait timeout.
- `waitTimeout` doesn't cap the first `GET` of `waitForSearch()`: its time to the headers is the smaller of
  `requestTimeout` and the remaining `deadline`, and it reads the whole body. The `wait_timeout` example keeps the
  search that a `waitTimeout` of `0` returns.
- The doc comments of `performSearch()` and `startSearch()` say that the terms are sent unchanged: identical terms are a
  `ValidationException`, and the API trims the others and merges those that become equal.
- `WebhookSigner::sampleBody()` is the recorded `search_succeeded` event of a complete depth-3 search, byte for byte
  the conformance contract's, so it is now a live event instead of a sandbox one. A test that needs a sandbox event
  replaces `"environment":"live"` in it, as the testing and webhook examples do.

### Fixed

- **Correction:** a status of `600` or more is not a 5xx server error: it is never retried and its `ApiException` isn't
  retryable.
- **Correction:** a timestamp whose RFC 3339 numeric offset moves its UTC time outside
  `0001-01-01T00:00:00Z` through `9999-12-31T23:59:59Z` now decodes as a missing timestamp.
- **Correction:** a `409` conflict sleep that returns late past `waitTimeout`, the `deadline` or `startSearch()`'s
  conflict budget now ends the call without another `POST`, and a `SearchOutcomeUnknownException` uses the `409`
  message whenever the last response was the typed `idempotency_key_in_progress` `409`, including after a later
  attempt got no response.
- **Correction:** `waitForSearch()` whose `deadline` has already passed before its first attempt now sends no request
  and raises a `SearchWaitTimeoutException` whose message ends `No request was sent, GET /search/{id}.`
- A poll whose body doesn't decode now carries the call's `idempotencyKey` when `performSearch()` sent one, and a
  `SearchWaitTimeoutException`'s `lastSearch` from a poll keeps the key and the `replayed` flag of its `POST`.
- A Cloudflare error's JSON `ray_id` is now read for `rayId` and `rayIds` on every attempt in attempt order, including
  redirects and errors after a response, with the same validation as `CF-Ray`: an empty, comma-joined or non-string
  value counts as missing.
- `MethodNotAllowedException::$statusCode` now carries the response's status instead of always being `405`, and a poll
  path encodes the search ID as a path segment.
- The Guzzle transport starts its body-inactivity limit when the response headers arrive and classifies a timeout
  against the current phase, so a slow header response isn't stopped as an inactive body. The body reader also treats
  an inactivity wait that ends the body as a timeout.
- A connection error from a failed body read now carries the underlying transport exception as its previous exception
  when there is one, instead of the internal `BodyFailure` wrapper.
- A failure of a PSR-17 factory while building a request for a PSR-18 client is now a `ConfigurationException`, not a
  raw factory exception, so it isn't retried or reported as a search whose outcome is unknown.
- A JSON object where a list belongs, such as an object `queries`, now decodes as an empty list instead of being read
  as a list of its values.
- `Webhooks::verify()` refuses a v1 body whose `queries` is a JSON object instead of a list.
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
- Every `429` is a retryable `RateLimitException`, whatever its body's `type`, which the exception keeps.
- A response header sent more than once counts as missing, and so does an `X-Request-Id` or `CF-Ray` value that holds
  a comma.
- `Retry-After` seconds are read as text and capped at a year (31,536,000 seconds), as is a date. A malformed `Date`
  header counts as absent, so a `Retry-After` date is measured from the local clock instead of being ignored.
- A timestamp decodes only from RFC 3339 with `Z` or an offset, where `T` and `Z` may be lower case and a longer
  fraction is truncated. A value without a zone, with a space for the `T`, or with a date or time that doesn't exist
  counts as missing.
- `ResponseMeta::$replayed` is `true` only when `Idempotent-Replayed`, trimmed of spaces and tabs, is `true` in any
  case.
- A `SearchOutcomeUnknownException` that a `deadline`, the `waitTimeout` or the 409 budget ended now has the last
  attempt's error as its previous exception, as one that ran out of retries already had.
- A retry draws its jitter for every sleep it starts, a sleep that a bound then cuts included, and draws nothing when
  the attempt ends the call, also when a bound had already passed when the response arrived.
- `Webhooks::verify()` keeps every query of a v1 body whose search status is `success`, a partial failure included;
  for another status, `queries` is empty, or `null` when the body's is. A live v1 body's top-level copies are removed
  by multiset subtraction, largest subtree first and among equal sizes the last listed first, so a root equal to a
  result nested under another root stays.
- `Webhooks::verify()` refuses a signing key that is empty or whose first or last character is a space, a control
  character or isn't printable ASCII, and a signature or timestamp header that is empty after trimming is
  `missing_header`.
- An exception that `performSearch()` raises after the search was created (a poll failed once the `POST` had
  answered) now has `retryable` set to `false` whatever its class, because performing the search again would create
  and charge a second one. Its message says so after the class's own text and before the request IDs: `Search {id} was
  created. To keep waiting for it, call waitForSearch("{id}"); don't perform it again.` The exception carries the
  `searchId`, including when the poll's body doesn't decode. A `NotFoundException` (the search is gone) keeps just its
  own message, as waiting for it would only fail again. `waitForSearch()` and every other call keep their own
  `retryable`.
- A poll that gets `429` over and over without a usable `Retry-After` now waits longer after each one (about 1 s, 2 s,
  4 s and so on up to 8 s, each with the usual jitter) and starts again from the shortest wait after any other
  response, instead of polling about once a second for the whole wait. A poll's `429` still doesn't count against
  `maxRetries`.
- A call whose `deadline` had already passed before its first attempt now sends nothing and raises an
  `ApiTimeoutException` with `attempts` 0 and a message that ends `No request was sent, GET /account.` (with the
  call's own method and path), instead of saying that no response arrived.
- A base URL with an empty port, such as `https://host:/v1.1`, is a `ConfigurationException`, like a port outside 1 to
  65535, and is never read as the scheme's default port.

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
