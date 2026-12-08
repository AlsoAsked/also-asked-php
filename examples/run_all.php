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
    'core/start_and_wait.php' => 'start_and_wait',
    'core/get_search.php' => 'get_search',
    'core/delete_search.php' => 'delete_search',
    'core/list_searches.php' => 'list_searches',
    'core/idempotency_key.php' => 'idempotency_key',
    'core/custom_http_client.php' => 'custom_http_client',
    'core/handle_errors.php' => 'handle_errors',
    'core/safe_resend.php' => 'safe_resend',
    'core/retry_loop.php' => 'retry_loop',
    'core/wait_timeout.php' => 'wait_timeout',
    'core/rate_limits.php' => 'rate_limits',
    'core/timeouts_and_cancellation.php' => 'timeouts_and_cancellation',
    'core/bulk_search.php' => 'bulk_search',
    'core/iterate_searches.php' => 'iterate_searches',
    'core/verify_webhook.php' => 'verify_webhook',
    'jobs/queue_job.php' => 'queue_job',
    'serverless/run_lambda.php' => 'serverless',
    'testing_example.php' => 'testing',
];

/** Names that run without an API session. */
const NO_SERVER = ['verify_webhook', 'testing'];

/**
 * Run every runnable example and report each failure.
 *
 * @throws RuntimeException
 */
function runAll(): int
{
    $failures = 0;
    foreach (RUNNABLE as $path => $name) {
        $command = [PHP_BINARY, __DIR__.'/run_example.php', in_array($name, NO_SERVER, true) ? '--no-server' : '--server', '--name', $name, $path];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException("{$path} could not be started");
        }
        $stdout = $pipes[1] ?? throw new RuntimeException('no stdout');
        $stderr = $pipes[2] ?? throw new RuntimeException('no stderr');
        $output = (string) stream_get_contents($stdout).(string) stream_get_contents($stderr);
        if (proc_close($process) !== 0) {
            ++$failures;
            fwrite(STDERR, "FAIL {$path}: {$output}\n");
        } else {
            echo "ok {$path}\n";
        }
    }
    echo count(RUNNABLE) - $failures, '/', count(RUNNABLE), " examples passed\n";

    return $failures === 0 ? 0 : 1;
}

exit(runAll());
