# Examples

Each file is one complete program, handler or test with one `// snippet:start` region. The examples are their own
Composer project (`composer.json` and `composer.lock` here), with the SDK as a path repository, so Laravel, Symfony and
the other framework dependencies never enter the SDK's own `composer.json`. PHPStan checks them at level 10 in CI.

From the repository root, install and check them in the CI image:

```console
ci/run.sh composer --working-dir=examples install
ci/run.sh tools/vendor/bin/phpstan analyse --no-progress --memory-limit=1G --configuration=examples/phpstan.neon.dist
```

## Run an example

`run_example.php` starts the conformance mock server (needs `python3`), opens the example's session, runs the file with
`ALSOASKED_API_KEY`, `ALSOASKED_BASE_URL` and `ALSOASKED_WEBHOOK_SIGNING_KEY` set to synthetic values, and compares its
stdout with `expected/<name>.txt`:

```console
ci/run.sh php examples/run_example.php core/quickstart.php --server
ci/run.sh php examples/run_example.php core/verify_webhook.php --no-server
ci/run.sh php examples/run_all.php
```

Pass `--write` to write the expected output, `--name` to pick another scenario, or set `ALSOASKED_BASE_URL` to use a
mock server you started yourself. To run a core example against your own account instead, set `ALSOASKED_API_KEY` (use
a sandbox key) and run `php examples/core/quickstart.php`.

## Index

| Example | Shows | Scenario |
|---|---|---|
| `core/quickstart.php` | Perform a search and print its questions | `quickstart` |
| `core/get_account.php` | Read the plan, credits and rate limit | `get_account` |
| `core/perform_search.php` | Every search input: language, region, depth, fresh, webhooks, coordinates, key | `perform_search` |
| `core/search_options.php` | A search with a language, a region and a depth | `search_options` |
| `core/start_and_wait.php` | Start a search, then wait for it with a bound | `start_and_wait` |
| `core/get_search.php` | Get one search and print every question depth-first | `get_search` |
| `core/delete_search.php` | Delete a search from the history | `delete_search` |
| `core/list_searches.php` | One page of history and the rate limit from its response | `list_searches` |
| `core/iterate_searches.php` | The whole history, resuming after a `RateLimitException` | `iterate_searches` |
| `core/verify_webhook.php` | Verify a delivery from its raw body and headers, no framework | `verify_webhook` (no server) |
| `core/sign_webhook.php` | Sign a sample webhook body for a test of your handler | `sign_webhook` (no server) |
| `core/idempotency_key.php` | Create the key before the call and keep it | `idempotency_key` |
| `core/custom_http_client.php` | Inject a Guzzle or a Symfony HttpClient | `custom_http_client` |
| `core/configuration.php` | `fromEnv()` with client options | `configuration` |
| `core/handle_errors.php` | One `catch` per exception class | `handle_errors` |
| `core/catch_errors.php` | The few catches most code needs, ending with the base class | `catch_errors` |
| `core/safe_resend.php` | Resend after `SearchOutcomeUnknownException` with the same key | `safe_resend` |
| `core/retry_loop.php` | Your own retry loop, the key created once outside it | `retry_loop` |
| `core/rate_limits.php` | Wait out a short 429, then read the budget | `rate_limits` |
| `core/timeouts_and_cancellation.php` | `requestTimeout`, `deadline:` and the key after a failure | `timeouts_and_cancellation` |
| `core/wait_timeout.php` | `SearchWaitTimeoutException` and resuming the wait | `wait_timeout` |
| `core/bulk_search.php` | About 1,000 terms in batches, stopping at a rate limit | `bulk_search` |
| `jobs/laravel_job.php` | A queued Laravel job that carries its key | `queue_job` via `jobs/queue_job.php` |
| `jobs/symfony_messenger.php` | A Messenger message and handler that carry the key | `queue_job` via `jobs/run_messenger.php` |
| `serverless/lambda_handler.php` | A Lambda-style handler: `startSearch`, `maxRetryWait: 0`, a deadline | `serverless` via `serverless/run_lambda.php` |
| `webhooks/laravel/` | A Laravel route and a job that fetches the finished search, in a minimal Laravel app | `webhooks/laravel/test_route.php` (no server) and `run_webhooks.php` |
| `webhooks/symfony/` | A Symfony controller with a `php -S` front controller | `webhooks/symfony/test_controller.php` (no server) and `run_webhooks.php` |
| `testing_example.php` | Your own code tested with a mock PSR-18 client and signed webhooks | `testing` (no server) |

`jobs/queue_job.php`, `jobs/run_messenger.php` and `serverless/run_lambda.php` are small runners that call the job and
the handler once, with no queue or Lambda runtime. `run_webhooks.php` serves each webhook handler on a loopback port with
`php -S` and has the mock server deliver six bodies to it: valid, tampered, stale, empty, from the other environment and
one above PHP's default `post_max_size`, for which the server runs with a raised limit.
