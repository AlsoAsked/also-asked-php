<?php

declare(strict_types=1);

/**
 * Run every runnable example against its example mock session; exit non-zero if any fails.
 *
 * Usage: php run_all.php
 */
const RUNNABLE = [
    'core/quickstart.php' => 'quickstart',
    'core/get_account.php' => 'get_account',
    'core/perform_search.php' => 'perform_search',
    'core/search_options.php' => 'search_options',
    'core/start_and_wait.php' => 'start_and_wait',
    'core/get_search.php' => 'get_search',
    'core/delete_search.php' => 'delete_search',
    'core/list_searches.php' => 'list_searches',
    'core/idempotency_key.php' => 'idempotency_key',
    'core/custom_http_client.php' => 'custom_http_client',
    'core/configuration.php' => 'configuration',
    'core/handle_errors.php' => 'handle_errors',
    'core/catch_errors.php' => 'catch_errors',
    'core/safe_resend.php' => 'safe_resend',
    'core/retry_loop.php' => 'retry_loop',
    'core/wait_timeout.php' => 'wait_timeout',
    'core/rate_limits.php' => 'rate_limits',
    'core/timeouts_and_cancellation.php' => 'timeouts_and_cancellation',
    'core/bulk_search.php' => 'bulk_search',
    'core/iterate_searches.php' => 'iterate_searches',
    'core/verify_webhook.php' => 'verify_webhook',
    'core/sign_webhook.php' => 'sign_webhook',
    'jobs/queue_job.php' => 'queue_job',
    'jobs/run_messenger.php' => 'queue_job',
    'serverless/run_lambda.php' => 'serverless',
    'testing_example.php' => 'testing',
    'webhooks/laravel/test_route.php' => 'webhook_laravel_test',
    'webhooks/symfony/test_controller.php' => 'webhook_symfony_test',
];

/** Names that run without an API session. */
const NO_SERVER = ['verify_webhook', 'sign_webhook', 'testing', 'webhook_laravel_test', 'webhook_symfony_test'];

/**
 * Run a command and report whether it passed.
 *
 * @param list<string> $command
 *
 * @throws RuntimeException
 */
function passes(array $command, string $label): bool
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException("{$label} could not be started");
    }
    $stdout = $pipes[1] ?? throw new RuntimeException('no stdout');
    $stderr = $pipes[2] ?? throw new RuntimeException('no stderr');
    stream_set_blocking($stdout, false);
    stream_set_blocking($stderr, false);
    $output = '';
    // Read both pipes as they fill, so a child that writes a lot to one never waits on the other.
    for ($open = [$stdout, $stderr]; $open !== []; $open = array_values(array_filter($open, static fn ($pipe): bool => !feof($pipe)))) {
        $read = $open;
        $write = null;
        $except = null;
        if (stream_select($read, $write, $except, 1) === false) {
            break;
        }
        foreach ($read as $pipe) {
            $output .= (string) fread($pipe, 65536);
        }
    }
    if (proc_close($process) !== 0) {
        fwrite(STDERR, "FAIL {$label}: {$output}\n");

        return false;
    }
    echo "ok {$label}\n";

    return true;
}

/**
 * Run every runnable example, then the webhook handlers under php -S, and report each failure.
 *
 * @throws RuntimeException
 */
function runAll(): int
{
    $failures = 0;
    foreach (RUNNABLE as $path => $name) {
        $command = [PHP_BINARY, __DIR__.'/run_example.php', in_array($name, NO_SERVER, true) ? '--no-server' : '--server', '--name', $name, $path];
        if (!passes($command, $path)) {
            ++$failures;
        }
    }
    if (!passes([PHP_BINARY, __DIR__.'/run_webhooks.php'], 'webhook deliveries')) {
        ++$failures;
    }
    $total = count(RUNNABLE) + 1;
    echo $total - $failures, '/', $total, " examples passed\n";

    return $failures === 0 ? 0 : 1;
}

exit(runAll());
