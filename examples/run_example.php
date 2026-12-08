<?php

declare(strict_types=1);

/**
 * Run one example against a mock session and compare its stdout with the expected file.
 *
 * Usage:
 *     php run_example.php core/quickstart.php --server
 *     ALSOASKED_BASE_URL=http://127.0.0.1:8080 php run_example.php core/quickstart.php
 *     php run_example.php core/verify_webhook.php --no-server
 *
 * Options: --server [path] starts the conformance mock server first (default conformance/mock/server.py),
 * --no-server runs an example that needs no API session, --name sets the scenario (default: the file name) and
 * --write writes the expected stdout.
 */

/**
 * Start the conformance mock server on a loopback port and return the process with its base URL.
 *
 * @return array{resource, string}
 *
 * @throws RuntimeException
 */
function startServer(string $server): array
{
    $process = proc_open(['python3', '-I', '-S', $server, '--port', '0'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('python3 could not be started');
    }
    $stdout = $pipes[1] ?? throw new RuntimeException('the mock server has no output');
    stream_set_timeout($stdout, 10);
    $line = fgets($stdout);
    if ($line === false || preg_match('~listening on (http://\S+)~', $line, $match) !== 1) {
        proc_terminate($process);

        throw new RuntimeException("the mock server didn't report its address");
    }

    return [$process, $match[1]];
}

/**
 * Open an example session and return the base URL the SDK should use.
 *
 * @throws RuntimeException
 */
function openSession(string $base, string $example): string
{
    $body = json_encode(['example' => $example, 'timeScale' => 0.01], JSON_THROW_ON_ERROR);
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => $body,
        'timeout' => 10,
    ]]);
    $reply = file_get_contents("{$base}/_mock/sessions", false, $context);
    $payload = $reply === false ? null : json_decode($reply, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !is_string($payload['baseUrl'] ?? null)) {
        throw new RuntimeException("the mock server has no session for {$example}");
    }

    return $payload['baseUrl'];
}

/**
 * Run the example in a subprocess and return its exit code, stdout and stderr.
 *
 * @param array<string, string> $env
 *
 * @return array{int, string, string}
 *
 * @throws RuntimeException
 */
function runExample(string $path, array $env): array
{
    $process = proc_open(
        [PHP_BINARY, $path],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        [...getenv(), ...$env],
    );
    if (!is_resource($process)) {
        throw new RuntimeException("{$path} could not be started");
    }
    $stdout = $pipes[1] ?? throw new RuntimeException('the example has no stdout');
    $stderr = $pipes[2] ?? throw new RuntimeException('the example has no stderr');
    $output = (string) stream_get_contents($stdout);
    $errors = (string) stream_get_contents($stderr);

    return [proc_close($process), $output, $errors];
}

/**
 * @param list<string> $args
 *
 * @throws RuntimeException
 */
function main(array $args): int
{
    $example = null;
    $name = null;
    $server = null;
    $noServer = false;
    $write = false;
    for ($i = 1; $i < count($args); ++$i) {
        $argument = $args[$i];
        $next = $args[$i + 1] ?? null;
        if ($argument === '--server') {
            $server = dirname(__DIR__).'/conformance/mock/server.py';
            if ($next !== null && str_ends_with($next, '.py')) {
                $server = $next;
                ++$i;
            }
        } elseif ($argument === '--no-server') {
            $noServer = true;
        } elseif ($argument === '--write') {
            $write = true;
        } elseif ($argument === '--name' && $next !== null) {
            $name = $next;
            ++$i;
        } else {
            $example = $argument;
        }
    }
    if ($example === null) {
        fwrite(STDERR, "usage: php run_example.php [--server [path]] [--no-server] [--name name] [--write] core/quickstart.php\n");

        return 2;
    }
    $name ??= basename($example, '.php');
    $expectedPath = __DIR__."/expected/{$name}.txt";

    $process = null;
    $base = getenv('ALSOASKED_BASE_URL');
    $base = $base === false || $base === '' ? null : $base;
    if ($server !== null) {
        [$process, $base] = startServer($server);
    }
    if ($base === null && !$noServer) {
        fwrite(STDERR, "set ALSOASKED_BASE_URL, pass --server, or use --no-server\n");

        return 2;
    }

    try {
        $env = [
            'ALSOASKED_API_KEY' => 'aa-sandbox-conformance'.str_repeat('0', 32),
            'ALSOASKED_WEBHOOK_SIGNING_KEY' => str_repeat('0', 96),
        ];
        if ($base !== null && !$noServer) {
            $env['ALSOASKED_BASE_URL'] = openSession($base, $name);
        }
        [$code, $stdout, $stderr] = runExample(__DIR__."/{$example}", $env);
    } finally {
        if ($process !== null) {
            proc_terminate($process);
            proc_close($process);
        }
    }

    if ($code !== 0) {
        fwrite(STDERR, $stdout.$stderr);

        return $code;
    }
    if ($write) {
        file_put_contents($expectedPath, $stdout);
        echo "wrote {$expectedPath}\n";

        return 0;
    }
    if (!is_file($expectedPath)) {
        fwrite(STDERR, "no expected output at {$expectedPath}; run with --write\n");

        return 2;
    }
    if ($stdout !== file_get_contents($expectedPath)) {
        fwrite(STDERR, "stdout differs from {$expectedPath}:\n{$stdout}");

        return 1;
    }

    return 0;
}

$args = [];
foreach (is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [] as $argument) {
    if (is_string($argument)) {
        $args[] = $argument;
    }
}

exit(main($args));
