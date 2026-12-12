# Internal changelog

The development history of this SDK: refactors, tests, tooling, CI and the other changes its users don't see. It
is written by hand, in the same commit as the change, in the format of [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Anything a user of the SDK needs to know about goes in [CHANGELOG.md](CHANGELOG.md) instead.

## [Unreleased]

## [2.0.1] - 2026-12-12

### Changed

- `run_webhooks.php` delivers a seventh body to each webhook handler: a depth-3 search of 320 terms with short values,
  whose keys with their dotted paths add up to more than the 20 MiB that Laravel 13's `TransformsRequest` allows. It
  checks the key bytes before it sends, and the handler servers get `memory_limit=1G`. The Laravel app answered it
  with 413 until `bootstrap/app.php` skipped `TrimStrings` and `ConvertEmptyStringsToNull` for the route. The 9 MiB
  body only ever tested `post_max_size`.
- `RetryPathsTest` covers the request ID of an exception after a `500` and then a reset: it was `null` before the fix,
  against CONTRACT.md's "the last value in `requestIds`". No conformance scenario asserts it, and the TypeScript SDK
  1.0.0 has the same gap. `ErrorClassificationTest` asserted the old `null`; it now asserts the fallback to
  `RequestIdentity::lastRequestId()`, and `null` when the call saw no request ID.
- The `GuzzleTransport` doc comment says that an injected Guzzle 7 client on its stream handler waits for the headers
  as long as `default_socket_timeout` allows, not that only `deadline` bounds it.
- The conformance submodule moves to contract-v1.1.23, whose snippet tooling also fills and records the tables of
  this SDK's page in the developer docs. Its reset scenarios now `require` that "the HTTP stack doesn't resend a
  request after a connection reset", and a case can carry its own `requires`. The runner checks the case's condition
  with the scenario's, and on the Symfony stacks skips a scenario only when the reset is on a GET, HEAD, OPTIONS,
  TRACE or QUERY request, which Symfony's curl client resends: `idempotency/first-request-never-arrived`, a reset
  POST, runs there and passes. Nothing in this SDK changes.
- The conformance submodule moves to contract-v1.1.20, whose snippet tooling also fills and records the developer
  docs' shared tables of SDKs and methods. Nothing in this SDK changes.
- The conformance submodule moves to contract-v1.1.19. The new `docs:check` task (in `mise run check`, and a CI
  step after the shared lint) clones the spec repo and lists the developer docs blocks the next docs sync changes;
  it fails only on a docs marker whose example region is gone.
- Every example that turns retries off says why, because readers and the developer docs copy examples as the
  recommended setup: `safe_resend` and `iterate_searches` say to keep the default in production, `retry_loop` that
  its loop does the retrying, and `configuration` (and so the README) what `maxRetries: 0` does. `bulk_search` no
  longer turns them off: its mock session never needed it, and a bulk job should let the SDK wait out a short rate
  limit.

## [2.0.0] - 2026-12-11

### Changed

- The README follows the new template of the conformance contract (v1.1.18): eleven short sections
  led by tasks, about half the length. The network and timeout notes, the blocking times, the large-body figures, the
  webhook delivery facts and the retry, serverless and queue-job recipes leave it for the SDK's docs page and
  `examples/`; the supported versions and the release verification move to SECURITY.md.
- Every runnable README block is still an example region. New: `core/search_options.php`, `core/catch_errors.php`,
  `core/configuration.php` and `core/sign_webhook.php`. `core/idempotency_key.php` reads as the README's recipe, and the
  Laravel webhook route keeps its deploy notes above the region, so the README shows the handler without them.
- `llms.txt` is removed, with its `export-ignore` line: nothing read it but the snippet sync and the eval.
- The quick start matches the TypeScript SDK's: the term "how to brew coffee" with the language `en` and the region
  `gb`, and the same printed lines (`status:` in lower case for a term that didn't succeed).
- The conformance submodule moves from contract-v1.1.17 to the contract-v1.1.18 tag, which holds this template, its
  README check and the mock sessions of the new examples.
- The in-process conformance run writes the normalised `trace` of each passed result (elapsed virtual time, the
  requests in order with their virtual time, each step's outcome), which the cross-SDK review compares; the scripted
  transport logs each request for it. The submodule stays at v1.1.16: the trace is described in the unreleased
  "Runners" text.
- The conformance contract is pinned at v1.1.17, which describes the conformance trace this SDK already writes.
- The conformance contract is pinned at v1.1.16, whose only contract change is wording: the README's webhook section
  states the large-body rule and the literal limit setting, which it already does.
- The README no longer names the conformance proxy case or `tools/memory-budget.php`, and its decode figure says a
  generated 45 MB depth-3 body, not a 1,000-term one (that is about 250 MB).
- The README's webhook section opens with the large-body rule and the literal `php.ini` lines, as the draft contract
  rule asks, because models that only read the prose left the 8M default and got a 413.
- The sample webhook body of `WebhookSigner` is a class constant, because with the dependencies the three-day Composer
  cooldown picks (php-code-coverage 14.6.0), the coverage report counted two statements of the returned heredoc in
  `sampleBody()` as missed.
- The README says what the contract asks of it: the scope of an idempotency key, and in its webhook facts that
  regenerating the signing key replaces it at once, that a handler that answers late gets the event again, that the
  certificate needs its full chain, that a retry's body is rebuilt from the current search state, and that an event is
  processed idempotently on the search ID and status and never branched on by the event type header. It also glosses
  "claim" for an idempotency key, and gives the late-delivery bandwidth figure (a 250 MB depth-3 body needs about
  67 Mbit/s) and that there is no redelivery after the last attempt. `llms.txt` opens with the package name.
- The default transport's choice of Guzzle handler, Symfony client and PSR-17 factory is split into small methods, so the
  branches that need a missing extension or package carry a coverage ignore and the rest are tested in
  `tests/TransportTest.php`.
- The conformance contract is pinned at v1.1.15. An untyped 409 on `POST /search` (a proxy's HTML, or JSON without `status` `idempotency_key_in_progress`) is no longer waited out as an idempotency conflict (`Policy::isConflict()`), and any earlier attempt without a response or with a 5xx lets a retried DELETE's typed `not_found` confirm the deletion, whatever order a 429 came in.
- Fixes from the pre-release review:
  - `resultsDepthFirst()` yields running integer keys, so `iterator_to_array()` keeps every result.
  - `waitTimeout` is validated like `deadline`: a NAN, infinite or negative value throws `InvalidArgumentException`.
  - An `X-RateLimit-Reset` too long to be a timestamp gives no rate limit instead of throwing.
  - A wait timeout straight after the POST carries that response's metadata.
  - `GuzzleTransfer` no longer stops a transfer a tick early when the limit is under one second, and an injected Guzzle client is no longer sent `stream => true`, which moved its default stack to the stream handler.
  - A poll's 429 without `Retry-After` backs off longer each time; `ValidationException` and `RateLimitException` report the response's status; no jitter is drawn for an attempt that ends the call; a `Retry-After` date must round-trip (a wrong weekday or "31 Feb" is refused); a missing date defaults to the epoch in UTC; a base URL with a query, fragment or user information is refused; `Webhooks::verify()` takes `$_SERVER` header keys.
  - The release workflow checks the tag against `Defaults::VERSION`, replaces a leftover draft release, and leaves out `SHA256SUMS` so the notes point at `gh release verify`; `composer.json` conflicts with Guzzle below 7.10 and Symfony HttpClient below 7.4.
  - Docblocks, the README, `llms.txt` and the Laravel and Symfony examples are corrected where the code contradicted them; the Symfony webhook controller takes a v1 body only for a search the app started.
- Follow-ups from the third review: the README and the `GuzzleTransport` docblock say that only an injected Guzzle 7 client on its stream handler lacks a header limit, that a non-integer timeout on curl can stop up to 0.5 s early, and which client versions the package needs; the package test requires Guzzle `^7.17.4 || ^8.0` and its exit trap no longer runs `kill 0`; `llms.txt` says to add `idempotencyKey` to your own options on a resend.
- Follow-ups from the second review of those fixes: an injected Guzzle 7 client of unknown handler gets the curl options (merged over its own `curl` option) so a stalled body is bounded again, and the README says to set `timeout` on an injected client that is on the stream handler; `requestTimeout` must be greater than zero; the early stop of a transfer is `max(limit - 0.5 s, limit / 2)`, so it grows with the limit; the Guzzle floor is 7.17.4, the lowest version Composer installs; tests cover the wait timeout's metadata after the POST, a poll's growing 429 backoff, the jitter draws, the status of `ValidationException` and `RateLimitException`, `waitTimeout` validation through the public methods, and the constructor's `requestTimeout` and `maxRetryWait`; the Laravel job example says to keep the queue's `retry_after` above its `$timeout`.
- The coverage floors hold `AlsoAskedClient.php`, `Config.php` and `Internal/Http/Transport/` at 100 % (the branches that need a missing extension or package are `@codeCoverageIgnore` with their reason), `WallClockConstructorRule` also refuses relative texts such as `today`, and the socket suite builds its default Guzzle transport through `TransportFactory::create(null)`.
- The three PHPStan rules of `tools/src/PHPStan` have fixtures in `tools/rule-fixtures`, which `composer rules` (part of `composer lint`) checks through `tools/check-rules.php`; `TransportTest` covers the PSR-18 failure path, the Symfony body's chunk handling and the factory's refusal of an unknown client.
- The development history moved from `CHANGELOG.md` to this file. `CHANGELOG.md` now lists only the changes users of the SDK need to know about, starting with "Initial release".
- `CHANGELOG.md`'s 2.0.0 entry is rewritten for users of the package; the notes it replaced are the 2.0.0 build log below.

## [2.0.0 build log]

Version 2.0.0 replaces the generated v1 client with a hand-written SDK for API v1.1. The `1.x` branch keeps v1.

### Added

- The SDK, in `AlsoAsked\Api`:
  - `AlsoAskedClient` with `getAccount`, `listSearches`, `getSearch`, `deleteSearch`, `performSearch`, `startSearch`,
    `waitForSearch` and `iterateSearches`, the retry, conflict, idempotency and deadline rules of the contract, and
    `newIdempotencyKey()`;
  - `SearchOptions` and `SearchInputs`, the type of `SearchOutcomeUnknownException::$searchInputs`;
  - read-only models in `Model`, the `Language` and `Region` enums generated from the contract's `locales.json`, and
    value objects for the statuses, so a value this SDK version doesn't know still reads;
  - the exceptions in `Exception`, which all extend `AlsoAskedException`, with messages that name the request ID or
    Ray ID, and a serialised form that keeps every error field and drops `getPrevious()` and the trace, which can hold
    the request with its `X-Api-Key`; a connection error's cause is a copy whose message starts with the failure's class
    name (`GuzzleHttp\Exception\ConnectException: cURL error 7`) and keeps its message and code, so `instanceof` on the
    client's exception class no longer works on `getPrevious()`; the copy holds no request. The client holds its key in a
    `SensitiveParameterValue`, so `print_r`, `var_dump`,
    `var_export` and `json_encode` of the client and of every error show no key;
  - `Webhooks::verify()` and `Testing\WebhookSigner`, with the tolerance checked against the clock's fraction;
  - transports for Guzzle 7 and 8 (curl and stream handlers), Symfony HttpClient and any PSR-18 client, with no
    redirects, per-request timeouts and the limits the README's Network section lists.
- Input checks before anything is sent: a term, language or region that isn't valid UTF-8 raises
  `InvalidArgumentException` naming it. The `deadline` of `iterateSearches()` bounds each page request, and a point in
  time bounds the whole walk. An integer field reads any JSON number: `110.0` and `1.1e2` are 110, a fraction is cut and
  a value outside the integer range stops at the limit, never a silent 0. `SearchOutcomeUnknownException::$searchInputs`
  keeps the options without the idempotency key, which the exception carries on its own. A failed keyed `POST /search`
  counts as proof that no search exists only for a typed
  400 `invalid_body`, 402 `insufficient_credits` or 422 response; a typed body on another status ends in
  `SearchOutcomeUnknownException` after an ambiguous attempt. A model's `serialize()` and `json_encode()` forms leave
  out `meta`, which describes one call; PHP's `==` can't skip a property, so two reads of one search differ under `==`
  by their `meta`.
- An injected Guzzle 8 client gets the SDK's limit on the wait for response headers, so a server that accepts a
  connection and never answers ends a call after `requestTimeout`. An injected Guzzle 7 client has no such limit
  except `deadline`, and the README says so.
- The README, `llms.txt` and `UPGRADE.md`, with example regions copied from CI-run examples.
  Every public client method, `Webhooks::verify()`, `Testing\WebhookSigner` and `Search::resultsDepthFirst()` has a code
  example in its doc comment, and the client's doc comments give the worst-case blocking times under the defaults and
  warn that an injected client that follows redirects sends the API key to the new host.
  The README's Network section says how each client picks up a proxy and a CA store (every client uses
  `HTTPS_PROXY`), which limits each client enforces, and that Symfony's curl client can send up to 9 requests for one
  call.
- `examples/`, its own Composer project with Laravel 13: every core operation, a Laravel job and a Symfony Messenger
  message, a Lambda-style handler, a Symfony controller, the README's Laravel webhook handler and a test with
  `Testing\WebhookSigner`.
- CI:
  - the shared checks (actionlint, zizmor, shellcheck, typos, rumdl, Vale, Biome, the README and snippet checks and
    the shared-file drift check) and `composer check` on PHP 8.5, through mise tasks that run the same way locally;
  - PHP 8.3 to 8.6 on the lowest and highest dependencies, with every conformance scenario in process and through the
    mock server on Guzzle (curl and stream), Symfony HttpClient (curl and native) and a Symfony client wrapped as
    `Psr18Client`, each with the client a scenario names injected through the constructor's own transport choice. Some
    scenarios are reported not applicable, each with its reason: six that count `GET` requests after a reset, on
    Symfony's curl client and on the `Psr18Client` over it, which resend a `GET`; `wire/injected-client-timeouts`
    where the client owns its timeouts (`Psr18Client`) or has no header-phase limit (an injected Guzzle 7 client); and,
    on the `Psr18Client` stack, every scenario that injects no client;
  - the results gate: `mise run results` merges the in-process and socket passes and checks every scenario with
    `check_results.py` against the committed, empty `conformance-skips.json`;
  - a coverage floor of 90 % of `src/` and 100 % of the exception, webhook, retry, error and body files, over the
    highest and the lowest dependencies;
  - the packaging test on PHP 8.3, and the names check against the contract's names table;
  - the examples job: every example against its mock session, and each webhook handler served with `php -S` and sent
    the mock server's six deliveries (valid, tampered, stale, empty, other environment and a body above PHP's default
    `post_max_size`), with its own test using `Testing\WebhookSigner`;
  - the sandbox smoke test, which runs a keyed start, the wait and a replay through
    `startSearch()` and `performSearch()` on the SDK-built client, the request counts and keys of `[server_error]`,
    `[unexpected_error]` and `[rate_limit]`, the free 402, `[error]`, `[no_results]`, `[delay 1]` and `[timeout]`, the
    negotiated HTTP version in its log, and a cleanup of its searches. A run that skips for low credits writes a
    `sandbox-smoke-skipped` warning annotation.
- `mise run release vX.Y.Z`, which runs the contract's release script and refuses a tag unless the push run is green
  and the smoke job ran its cases, and a release workflow on a `v*` tag that checks the CI run on the tagged commit,
  waits for Packagist's `p2` data to name this repository and that commit, then publishes the GitHub release with the
  source archive's hash.
- The development tools, in `tools/` with their own lockfile under a 7-day Composer cooldown: PHPStan at level 10
  with bleedingEdge, every strict rule, the deprecation and PHPUnit rules, checked exceptions and a rule that every
  public symbol has a summary; php-cs-fixer; shipmonk/composer-dependency-analyser. `ci/run.sh` runs them, PHPUnit,
  `composer validate --strict` and `composer audit` in a digest-pinned PHP 8.5 image.

### Changed

- `composer.json` requires PHP 8.3 (version 1 said 7.4), ext-hash, ext-json and the PSR-18, PSR-17 and PSR-7
  interfaces only, and suggests Guzzle, or Symfony HttpClient with `nyholm/psr7`. It has no `version` field. The README
  says `nyholm/psr7` is needed only to wrap a Symfony client as `Psr18Client`, and that its redirects must be off.
- The API version moves from v1 to v1.1: the default `depth` is 2, where API v1 defaulted to 3, so pass `depth: 3` in
  `SearchOptions` to keep the old results (a depth of 3 costs four credits per term without stored results). Searches
  made through API v1 still deliver webhook events in the version 1 format, which `Webhooks::verify()` reads.
- The conformance contract is a git submodule at `conformance/`, at `contract-v1.1.11`, with its shared
  `.editorconfig` and `.gitattributes` blocks and its Vale and Biome configs. `.gitattributes` keeps everything but
  `src/` and the docs out of the Composer dist.
- The README's Laravel webhook handler now opens with two "before you deploy" steps: raise `post_max_size` above PHP's
  8M default (a larger delivery gets a 413 before the handler runs), and keep the route out of CSRF protection, with
  `routes/api.php` or `preventRequestForgery(except: [...])`. In Laravel 13 `withoutMiddleware([ValidateCsrfToken::class])`
  doesn't remove it. The eval's PHP runs failed on both.

### Removed

- **Breaking:** the version 1 client, `AlsoAsked\Api\Client`, with its generated models and normalisers. The Jane
  OpenAPI code, `generate.sh`, `openapi.yaml`, its php-cs-fixer config and the API specification submodule go with it,
  and stay on the `1.x` branch. `Client::create()` throws a `LogicException` that points to `UPGRADE.md`, which maps
  version 1 to version 2.
