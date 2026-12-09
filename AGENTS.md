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
  nesting 3 and 120 columns (the generated `Language` and `Region` enums are left out, and `WebhookSigner::sampleBody()`
  is one JSON line). PHPStan (`phpstan.neon.dist`) adds the phpat layering rules in `tools/src/Architecture/Layering.php`,
  spaze's disallowed calls (the clock, date and time-parsing functions, `new DateTime` without text to parse, the
  environment and debug output each have one home; `new DateTimeImmutable('now')` is not caught), ShipMonk's dead-code and
  strict rules, and two rules of ours in `tools/src/PHPStan/`: `DocSummaryRule` (a summary on every method
  of `src/Internal`, private ones too, and on a public type's public members) and `InternalMethodShapeRule` (at most
  five parameters, and no boolean that selects what a method does). Don't add a baseline or an ignore: change the code.
- `src/Internal` layers: `Time` (clock, deadlines, `CallBounds`) reads nothing; `Decode` (JSON to models) reads only the
  models; `Http` (one exchange: `Response`, `ErrorBody`, `BodyReader`) reads Time and Decode, and `Http\Transport` (the
  Guzzle, Symfony and PSR-18 adapters) reads Http and Time; `Error` (`ErrorClassifier`, `Messages`, `ErrorFactory`) reads
  Http, Decode and Time; `Retry` (`Requester`, `Policy`, the `Call` kinds, `AttemptLog`) reads those and Error, and with
  `ClientFactory` is the only code that names a transport; `Operation` (what each client method does:
  `SearchLifecycle`, `SearchRequest`, `WebhookVerifier`) may read every layer. `Config`, `Defaults`, `Seams`, `Engine`
  and `ClientFactory` stay in the root: `Config` and `Seams` are read only by Retry, Operation and the wiring, and only
  `ClientFactory` names `AlsoAskedClient`. `Defaults` has to stay in the root because the release tooling reads its
  version. `tools/src/Architecture/Layering.php` holds these rules.
