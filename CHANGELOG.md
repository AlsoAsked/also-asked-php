# Changelog

All notable changes to this package are documented in this file. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this package follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Version 2.0.0 replaces the generated v1 client with a hand-written SDK for API v1.1. The `1.x` branch keeps v1.

### Added

- The implementation of the 2.0.0 surface, in place of the stub: the client with `getAccount`, `listSearches`,
  `getSearch`, `deleteSearch`, `performSearch`, `startSearch`, `waitForSearch` and `iterateSearches`, the retry,
  conflict and deadline rules of the contract, hand-written hydration of the models, the exceptions' messages, the
  webhook check, `Testing\WebhookSigner`, and transports for Guzzle, Symfony HttpClient and any PSR-18 client.
- The conformance runner, `tests/run-conformance.php`: every scenario in process on virtual time, and through the mock
  server on Guzzle (curl and stream handlers), Symfony HttpClient (curl and native) and a Symfony client wrapped as
  `Psr18Client`, with the client a scenario names injected through the constructor's own transport choice. The
  conformance submodule moves to `contract-v1.1.4`. Six scenarios that count `GET` requests after a reset are not
  applicable on Symfony's curl client, which resends a `GET` itself.
- CI on PHP 8.3 to 8.6 on the lowest and highest dependencies, with the scenarios through Guzzle (curl and stream)
  and Symfony HttpClient (curl and native), a coverage floor (90 % of `src/`, 100 % of the webhook, retry, error and body
  files, over the highest and the lowest dependencies), the packaging test on PHP 8.3, the examples job and the sandbox
  smoke test. The examples cover every core
  operation, a Laravel job and a Symfony Messenger message, a Lambda-style handler, a Symfony webhook controller and a
  test with `Testing\WebhookSigner`.
- The webhook handlers run in CI: the README's Laravel handler, in a minimal Laravel app, and the Symfony controller are
  each served with `php -S` and get the mock server's six deliveries (valid, tampered, stale, empty, other
  environment and a body above PHP's default `post_max_size`), and each has an in-process test with
  `Testing\WebhookSigner`. The Messenger handler runs against its mock session like the Laravel job.
- The README and `llms.txt` carry the example regions of plan section 2.17 (retrying yourself, queue jobs, rate
  limits, blocking times, the HTTP client, the quick start, the safe resend, the Laravel handler and the error
  classes), and the snippet check in `mise run lint:shared` now runs in full, so an operation or helper without a
  region fails it. `get_search.php` shows `isDeleted()` and `isComplete()`, and `safe_resend.php` checks
  `retryBefore`.
- The conformance results gate: `mise run results` runs the in-process pass and the socket pass through Guzzle's curl
  handler, merges them with `tools/merge-results.php` and checks every scenario with `check_results.py` against the
  committed, empty `conformance-skips.json`. CI runs it, so a silently dropped scenario fails the build.
- The sandbox smoke test (`tools/sandbox-smoke.php`) follows plan section 4.6: a keyed start, the wait and a replay
  through `startSearch()` and `performSearch()` on the SDK-built client, the request counts and keys of
  `[server_error]`, `[unexpected_error]` and `[rate_limit]` (with `maxRetries: 0` and `maxRetryWait: 0` as well), the
  free 402, `[error]`, `[no_results]`, `[delay 1]` and `[timeout]`, an iterator stopped after a few items, the
  negotiated HTTP version in its log, and a cleanup of the searches it created.
- `mise run release vX.Y.Z`, which runs the contract's release script: it refuses a tag unless the push run is green
  and the sandbox smoke job ran its cases. A smoke test that skips for low credits or rate limit now writes a
  `sandbox-smoke-skipped` warning annotation, which the script reads as not run.
- The release workflow, which runs on a `v*` tag: it checks the CI run on the tagged commit, waits for Packagist's
  `p2` data to name this repository and that commit, then publishes the GitHub release with the source archive's hash.
- The SDK conformance contract as a git submodule at `conformance/` (commit fc35551), with its shared
  `.editorconfig` and `.gitattributes` blocks and its Vale and Biome configs; `.gitattributes` keeps everything but
  `src/` and the docs out of the Composer dist.
- A signature-only stub of the 2.0.0 public surface, for review before the contract freeze: `AlsoAskedClient`,
  `SearchOptions`, `Webhooks`, `Testing\WebhookSigner`, the models in `AlsoAsked\Api\Model`, the enums and their
  value objects in `AlsoAsked\Api\Enum`, the exceptions in `AlsoAsked\Api\Exception`, and the version 1
  `AlsoAsked\Api\Client`, whose `create()` points to UPGRADE.md. Every other method throws a `LogicException` until it
  is implemented.
- `AlsoAsked\Api\SearchInputs`, the type of `SearchOutcomeUnknownException::$searchInputs` in place of an array
  shape: the `terms` as sent, in order, and the `options` the call passed, as the names table at fc35551 lists them.
- The exceptions' serialised form, implemented ahead of the rest of the stub: `__serialize()` keeps the message,
  code, file, line and every error field (scalars, lists and SDK value objects) and drops only `getPrevious()` and the
  trace, which can hold the request with its `X-Api-Key`; `__unserialize()` restores them, with an empty trace.
- The `Language` and `Region` enums, generated from the contract's `locales.json` by `tools/generate-locales.php`.
- The development tools, in `tools/` with their own lockfile under a 7-day Composer cooldown: PHPStan at level 10
  with bleedingEdge, every strict rule, the deprecation and PHPUnit rules, checked exceptions and a rule that every
  public symbol has a summary; php-cs-fixer; shipmonk/composer-dependency-analyser. `ci/run.sh` runs them, PHPUnit,
  `composer validate --strict` and `composer audit` in a digest-pinned PHP 8.5 image, through `composer check`.
- The names check: `tools/surface.php` lists the exported names with Reflection, skipping `@internal` symbols, for
  `conformance/tools/surface.py` to compare with the contract's names table.
- The README draft, and the `quickstart`, `handle_errors` and Laravel webhook handler examples in `examples/`, its own
  Composer project with Laravel 13, type-checked by PHPStan against the stub. The README's code blocks are copies of
  the example regions.
- A second php-cs-fixer config for the examples, `examples/.php-cs-fixer.dist.php`: the SDK's rules without
  `native_function_invocation`, so the examples and the README call `response()` and `env()`, not `\response()`.
  `composer cs` and `composer fmt` run both configs.
- CI runs the shared checks (actionlint, zizmor, shellcheck, typos, rumdl, Vale, Biome, the README and snippet
  checks and the shared-file drift check), `composer check` on PHP 8.5 and the names check, all through mise tasks
  that run the same way locally (`mise run check`, which runs the names check after `composer check`, since both
  install the Composer projects).

### Changed

- The conformance submodule moves to 234d219, the commit the contract-v1.0.0 tag will name.
- `composer.json` requires PHP 8.3, ext-hash, ext-json and the PSR-18, PSR-17 and PSR-7 interfaces only, suggests
  Guzzle or Symfony HttpClient, and has no `version` field. `nyholm/psr7` is suggested only for a Symfony client
  wrapped as `Psr18Client`.
- The README's Network section says how each client picks up a proxy and a CA store (every client uses
  `HTTPS_PROXY`), which limits each client enforces, and that Symfony's curl client can send up to 9 requests for one
  call.
- An injected Guzzle 8 client gets the SDK's limit on the wait for response headers, so a server that accepts a
  connection and never answers ends a call after `requestTimeout`; an injected Guzzle 7 client is bounded by
  `deadline` alone, as the README now says.
- The `deadline` of `iterateSearches()` bounds each page request, as the contract says, and a point in time bounds the
  whole walk.
- A term, language or region that isn't valid UTF-8 raises `InvalidArgumentException` naming it before anything is
  sent, in place of a `JsonException`.

### Removed

- The generated v1 client from `main`: the Jane OpenAPI code, `generate.sh`, `openapi.yaml`, its php-cs-fixer config
  and the API specification submodule. They stay on the `1.x` branch.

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
