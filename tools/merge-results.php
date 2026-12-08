<?php

declare(strict_types=1);

/*
 * Merge the in-process and socket results documents of tests/run-conformance.php into one, combining the pass names.
 *
 * A scenario whose runs end differently is a failure: no pass hides behind another pass's skip or not-applicable.
 *
 *     php tools/merge-results.php build/results-in-process.json build/results-socket.json build/results.json
 */

/**
 * @return array<string, mixed>&array{results: array<string, array{status: string, pass?: list<string>, reason?: string}>}
 */
function readResults(string $path): array
{
    $document = \json_decode((string) \file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (!\is_array($document) || !\is_array($document['results'] ?? null)) {
        throw new RuntimeException("{$path} is not a results document");
    }

    // @var array{results: array<string, array{status: string, pass?: list<string>, reason?: string}>}&array<string, mixed> $document
    return $document;
}

if ($argc !== 4) {
    \fwrite(STDERR, "usage: merge-results.php <in-process> <socket> <output>\n");

    exit(2);
}

$merged = \readResults($argv[1]);
foreach (\readResults($argv[2])['results'] as $key => $result) {
    $existing = $merged['results'][$key] ?? null;
    if ($existing === null) {
        $merged['results'][$key] = $result;

        continue;
    }
    if ($existing['status'] !== $result['status']) {
        $failing = $existing['status'] === 'failed' ? $existing : ($result['status'] === 'failed' ? $result : null);
        $existing['reason'] = $failing['reason'] ?? "{$existing['status']} in one run, {$result['status']} in another";
        $existing['status'] = 'failed';
    }
    $passes = \array_values(\array_unique([...($existing['pass'] ?? []), ...($result['pass'] ?? [])]));
    \sort($passes);
    $existing['pass'] = $passes;
    $merged['results'][$key] = $existing;
}
\file_put_contents($argv[3], \json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
