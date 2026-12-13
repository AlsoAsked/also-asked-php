<?php

declare(strict_types=1);

/**
 * Serve each webhook handler on a loopback port with php -S and have the conformance mock server deliver to it.
 *
 * Every handler gets the seven deliveries of the webhook examples: a valid body, a tampered one, a stale one, an empty
 * one, a valid one from the other environment, a body above PHP's default post_max_size, which the server is started
 * with a raised limit for, and a search whose JSON keys, with their dotted paths, add up to more than the 20 MiB that
 * Laravel 13's TrimStrings and ConvertEmptyStringsToNull allow. The empty body must also leave a log line.
 *
 * Usage: php run_webhooks.php
 */
use AlsoAsked\Api\Testing\WebhookSigner;

require __DIR__.'/vendor/autoload.php';

require __DIR__.'/mock_server.php';

const SIGNING_KEY = '000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000';

/** The status each kind of delivery gets. */
const EXPECTED = [
    'valid' => 204,
    'tampered' => 401,
    'stale' => 401,
    'empty' => 204,
    'other-environment' => 204,
    'large' => 204,
    'many-keys' => 204,
];

/** Above PHP's default post_max_size of 8 MiB, below the 16 MiB the server is started with. */
const LARGE_BYTES = 9 * 1024 * 1024;

/** The key bytes Laravel 13's TransformsRequest middleware allows in a JSON body before it answers 413. */
const LARAVEL_MAX_KEY_BYTES = 20 * 1024 * 1024;

/** Terms of the many-keys search, each shaped like the mock server's large searches: 4 roots, 8 and then 3 children. */
const MANY_KEYS_TERMS = 320;

/** Each handler: its document root and the environment its app needs. */
const HANDLERS = [
    'laravel' => [
        'root' => 'webhooks/laravel/public',
        'env' => [
            'APP_ENV' => 'local',
            'APP_KEY' => 'base64:a2V5a2V5a2V5a2V5a2V5a2V5a2V5a2V5a2V5a2V5a2U=',
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'null',
            'LOG_CHANNEL' => 'errorlog',
        ],
        'path' => '/api/alsoasked/webhook',
    ],
    'symfony' => [
        'root' => 'webhooks/symfony/public',
        'env' => [],
        'path' => '/alsoasked/webhook',
    ],
];

/**
 * Find an unused loopback port.
 *
 * @throws RuntimeException
 */
function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
    if ($socket === false) {
        throw new RuntimeException("no free port: {$message}");
    }
    $name = stream_socket_get_name($socket, false);
    fclose($socket);
    if ($name === false) {
        throw new RuntimeException('no free port');
    }

    return (int) substr($name, (int) strrpos($name, ':') + 1);
}

/**
 * Wait until the PHP server accepts connections.
 *
 * @throws RuntimeException
 */
function waitForPort(int $port): void
{
    for ($attempt = 0; $attempt < 200; ++$attempt) {
        $socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.1);
        if ($socket !== false) {
            fclose($socket);

            return;
        }
        usleep(50_000);
    }

    throw new RuntimeException("the handler on port {$port} didn't start");
}

/**
 * One generated result with its children, with short values, so the keys make up most of the body.
 *
 * @param list<int> $position
 *
 * @return array<string, mixed>
 */
function generatedResult(array $position, int $level): array
{
    $children = [];
    if ($level < 3) {
        for ($index = 1; $index <= ($level === 1 ? 8 : 3); ++$index) {
            $children[] = generatedResult([...$position, $index], $level + 1);
        }
    }

    return [
        'question' => 'Question '.implode('.', $position).'?',
        'position' => $position,
        'answer_excerpt' => 'An answer.',
        'answer_href' => 'https://example.com/'.implode('-', $position),
        'answer_page_title' => 'Example',
        'ai_overview' => false,
        'ai_overview_hrefs' => null,
        'ai_overview_page_titles' => null,
        'results' => $children,
    ];
}

/**
 * The sample webhook event with a depth-3 search of MANY_KEYS_TERMS terms.
 *
 * @throws JsonException
 * @throws RuntimeException
 */
function manyKeysBody(): string
{
    $event = json_decode(WebhookSigner::sampleBody(), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($event)) {
        throw new RuntimeException('the sample webhook body is not an object');
    }
    $roots = [];
    for ($index = 1; $index <= 4; ++$index) {
        $roots[] = generatedResult([$index], 1);
    }
    $event['environment'] = 'sandbox';
    $event['depth'] = 3;
    $event['queries'] = [];
    for ($term = 1; $term <= MANY_KEYS_TERMS; ++$term) {
        $event['queries'][] = ['term' => "term {$term}", 'status' => 'success', 'language_fallback' => false, 'region_fallback' => false, 'results' => $roots];
    }

    return json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

/**
 * The key bytes of a decoded body as Laravel counts them: each key with its dotted path.
 *
 * @param array<array-key, mixed> $data
 */
function keyBytes(array $data, string $prefix = ''): int
{
    $bytes = 0;
    foreach ($data as $key => $value) {
        $bytes += strlen($prefix) + strlen((string) $key);
        if (is_array($value)) {
            $bytes += keyBytes($value, $prefix.$key.'.');
        }
    }

    return $bytes;
}

/**
 * Ask the mock server to sign and deliver one webhook, and return its record of the delivery.
 *
 * @return array{status: int, bytes: int}
 *
 * @throws RuntimeException
 */
function deliver(string $mock, string $url, string $kind): array
{
    $spec = ['url' => $url, 'signingKey' => SIGNING_KEY, 'kind' => $kind, 'environment' => 'sandbox'];
    if ($kind === 'large') {
        $spec['bytes'] = LARGE_BYTES;
    }
    if ($kind === 'many-keys') {
        $body = manyKeysBody();
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || keyBytes($decoded) <= LARAVEL_MAX_KEY_BYTES) {
            throw new RuntimeException("the many-keys body doesn't reach Laravel's limit on key bytes");
        }
        // The mock server signs and sends a body given as base64 for a valid delivery.
        $spec['kind'] = 'valid';
        $spec['base64'] = base64_encode($body);
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => json_encode($spec, JSON_THROW_ON_ERROR),
        'timeout' => 60,
        'ignore_errors' => true,
    ]]);
    $reply = file_get_contents("{$mock}/_mock/deliver", false, $context);
    $record = $reply === false ? null : json_decode($reply, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($record) || !is_int($record['status'] ?? null) || !is_int($record['bytes'] ?? null)) {
        throw new RuntimeException("the mock server couldn't deliver a {$kind} body to {$url}");
    }

    return ['status' => $record['status'], 'bytes' => $record['bytes']];
}

/**
 * Run the six deliveries against one handler and return the failures.
 *
 * @param array{root: string, env: array<string, string>, path: string} $handler
 *
 * @return list<string>
 *
 * @throws RuntimeException
 */
function check(string $name, array $handler, string $mock): array
{
    $port = freePort();
    $root = __DIR__.'/'.$handler['root'];
    $process = proc_open(
        [PHP_BINARY, '-d', 'post_max_size=16M', '-d', 'memory_limit=1G', '-S', "127.0.0.1:{$port}", '-t', $root, $root.'/index.php'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        [...getenv(), ...$handler['env'], 'ALSOASKED_WEBHOOK_SIGNING_KEY' => SIGNING_KEY],
    );
    if (!is_resource($process)) {
        throw new RuntimeException("{$name} could not be started");
    }
    $errors = $pipes[2] ?? throw new RuntimeException('the handler has no stderr');
    stream_set_blocking($errors, false);
    $failures = [];

    try {
        waitForPort($port);
        foreach (EXPECTED as $kind => $status) {
            $record = deliver($mock, "http://127.0.0.1:{$port}{$handler['path']}", $kind);
            if ($record['status'] !== $status) {
                $failures[] = "{$name} {$kind}: {$record['status']}, expected {$status}";
            }
            if ($kind === 'large' && $record['bytes'] <= 8 * 1024 * 1024) {
                $failures[] = "{$name} large: only {$record['bytes']} bytes, which is under PHP's default post_max_size";
            }
        }
        usleep(100_000);
        if (!str_contains((string) stream_get_contents($errors), 'AlsoAsked webhook body could not be read')) {
            $failures[] = "{$name} empty: no log line";
        }
    } finally {
        proc_terminate($process);
        proc_close($process);
    }

    return $failures;
}

/**
 * @throws RuntimeException
 */
function runWebhooks(): int
{
    [$process, $mock] = startServer(dirname(__DIR__).'/conformance/mock/server.py');
    $failures = [];

    try {
        foreach (HANDLERS as $name => $handler) {
            $found = check($name, $handler, $mock);
            echo $found === [] ? "ok {$name}\n" : '';
            array_push($failures, ...$found);
        }
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL {$failure}\n");
    }

    return $failures === [] ? 0 : 1;
}

exit(runWebhooks());
