<?php

declare(strict_types=1);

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
