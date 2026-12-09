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
