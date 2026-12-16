# Agent notes

- Run all PHP and Composer commands through `ci/run.sh`, which runs them in the pinned PHP image with the repository at
  `/app`: `ci/run.sh composer check` (php-cs-fixer, PHPStan, locale drift, dependency checks, `composer audit` and
  PHPUnit), then `mise run check` for the shared checks, the names check and the conformance results (`mise run results`).
  Never use the host's `php` or `composer`.
  `ci/run.sh 8.3 ...` picks another version, and `8.5-coverage` is the image with pcov.
- The contract is `conformance/CONTRACT.md` (the submodule; never edit it). Public names must match
  `conformance/contract/names.json`; `mise run names` checks them. Anything outside the 2.13 surface is `@internal`.
- Scenarios: `ci/run.sh php tests/run-conformance.php --mode=in-process`, or `--mode=socket --http=guzzle-curl`
  (also `guzzle-stream`, `symfony-curl`, `symfony-native`, `symfony-psr18`). PHPUnit runs both.
- Generated file, don't edit: `src/Enum/Language.php` and `src/Enum/Region.php` (`composer fmt`).
- The version constant is `Defaults::VERSION` in `src/Internal/Defaults.php`. The tag is the publish: no tag until the
  owner asks for one.
- Dev tools live in `tools/` (own lockfile, PHP 8.5 only); the examples are their own Composer project in `examples/`.
- Lint (`composer lint`, part of `composer check`): php-cs-fixer is the only formatter. PHP_CodeSniffer with the Slevomat
  sniffs (`phpcs.xml.dist`) holds `src/` and `tools/src/` to cognitive complexity 10, 40 lines a method, 300 a class,
  nesting 3 and 120 columns (the generated `Language` and `Region` enums are left out, and `WebhookSigner::SAMPLE_BODY`
  is one JSON line). PHPStan (`phpstan.neon.dist`) adds the phpat layering rules in `tools/src/Architecture/Layering.php`,
  spaze's disallowed calls (the clock and every date or time-parsing function that reads it, `createFromFormat()` outside
  the two files whose formats name every field, the environment and debug output each have one home), ShipMonk's
  dead-code and strict rules, and three rules of ours in `tools/src/PHPStan/`: `DocSummaryRule` (a one-line summary,
  one sentence on one line before any blank line or tag, on every method of `src/Internal`, private ones too, and on a
  public type's public members), `InternalMethodShapeRule` (at most five parameters, waived only for the constructor of
  a readonly value object that has no method but returns, so a service with injected collaborators stays at five; and
  no boolean that selects what a method does) and `WallClockConstructorRule` (`new DateTime` and `new DateTimeImmutable`
  in `src/` need text to parse that isn't empty, `now` or another relative text such as `today`, by position or by the
  name `datetime`).
  A variable that holds `now` isn't caught. Don't add a baseline or an ignore: change the code.
  `composer rules` (part of `composer lint`) runs `tools/check-rules.php`, which analyses the fixtures of
  `tools/rule-fixtures/<rule>/` with that rule alone: each `// expect: <text>` line at the top of a fixture is an
  error the rule must report, and a fixture without one must stay clean. Change a rule together with its fixtures.
  The only ignores in `phpstan.neon.dist` (an unmatched one fails the run) are, by path: `tests/Conformance/*` (the
  runner reads untyped scenario JSON: the shipmonk `arithmeticOnNonNumber`, `comparingNonComparableTypes`,
  `forbiddenCast`, `stringInterpolationWithNull` and `unsafeArrayKey`, `publicPropertyNotReadonly` for its mutable test
  doubles, and the offset, cast, unpacking, iteration, `return.type`, `assign.propertyType` and
  `missingType.checkedException` complaints about decoded JSON); `tests/RunnerNegativeControlsTest.php` and
  `tools/sandbox-smoke.php` (`publicPropertyNotReadonly`); `tests/ConformanceTest.php` and
  `tests/ConformanceSocketTest.php` (`offsetAccess.notFound`, `argument.type`); `tests/run-conformance.php`
  (`offsetAccess.notFound`, `argument.type`, `classConstant.internalClass`); `tests/AlsoAskedClientTest.php` (the two
  deprecation identifiers for the version 1 client); `tests/*Test.php` (`missingType.checkedException`, as PHPUnit
  fails a test on any exception); and `src/AlsoAskedClient.php` (`shipmonk.nonNormalizedType`, for the `@throws` of
  `performSearch()` and `startSearch()` that names the exception carrying the resend key).
- `src/Internal` layers: `Time` (clock, deadlines, `CallBounds`) reads nothing; `Decode` (JSON to models) reads only the
  models; `Http` (one exchange: `Response`, `ErrorBody`, `BodyReader`) reads Time and Decode, and `Http\Transport` (the
  Guzzle, Symfony and PSR-18 adapters) reads Http and Time; `Error` (`ErrorClassifier`, `Messages`, `ErrorFactory`) reads
  Http, Decode and Time; `Retry` (`Requester`, `Policy`, the `Call` kinds, `AttemptLog`) reads those and Error, and with
  `ClientFactory` is the only code that names a transport; `Operation` (what each client method does:
  `SearchLifecycle`, `SearchRequest`, `WebhookVerifier`) may read every layer. `Config`, `Defaults`, `Seams`, `Engine`
  and `ClientFactory` stay in the root, with `Tuning` (the options `Config` checks), `BaseUrl` (the base URL checks
  `Config` runs) and `ExcludesMeta` (the models' trait):
  `Config` and `Seams` are read only by Retry, Operation and the wiring, and only
  `ClientFactory` names `AlsoAskedClient`. `Defaults` has to stay in the root because the release tooling reads its
  version. `tools/src/Architecture/Layering.php` holds these rules.
- `CHANGELOG.md` is for people skimming a release: one short line per change, saying what changed for the user,
  with no edge cases, mechanism or test detail. That detail goes in `the changelog`, in the same commit.
