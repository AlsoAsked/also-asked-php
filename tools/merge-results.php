<?php

declare(strict_types=1);

/*
 * Merge the in-process and socket results documents of tests/run-conformance.php into one, combining the pass names.
 *
 * A scenario whose runs end differently is a failure: no pass hides behind another pass's skip or not-applicable. A
 * pass that a runtime condition left out stays named under `notApplicable`, beside the passes that ran.
 *
 *     php tools/merge-results.php build/results-in-process.json build/results-socket.json build/results.json
 */

/**
 * @return array<string, mixed>
 */
function readDocument(string $path): array
{
    $document = \json_decode((string) \file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (!\is_array($document) || !\is_array($document['results'] ?? null)) {
        throw new RuntimeException("{$path} is not a results document");
    }

    return $document;
}

/**
 * @param array<string, mixed> $document
 *
 * @return array<string, array<string, mixed>>
 */
function resultsOf(array $document): array
{
    $results = [];
    foreach (\is_array($document['results'] ?? null) ? $document['results'] : [] as $key => $result) {
        if (\is_array($result)) {
            $results[(string) $key] = $result;
        }
    }

    return $results;
}

/**
 * @param array<string, mixed> $result
 *
 * @return list<string>
 */
function passesOf(array $result): array
{
    return \array_values(\array_filter(\is_array($result['pass'] ?? null) ? $result['pass'] : [], \is_string(...)));
}

$arguments = \is_array($_SERVER['argv'] ?? null) ? \array_values(\array_filter($_SERVER['argv'], \is_string(...))) : [];
if (\count($arguments) !== 4) {
    \fwrite(STDERR, "usage: merge-results.php <in-process> <socket> <output>\n");

    exit(2);
}

$document = \readDocument($arguments[1]);
$merged = \resultsOf($document);
foreach (\resultsOf(\readDocument($arguments[2])) as $key => $result) {
    $existing = $merged[$key] ?? null;
    if ($existing === null) {
        $merged[$key] = $result;

        continue;
    }
    if ($existing['status'] !== $result['status']) {
        $failing = $existing['status'] === 'failed' ? $existing : ($result['status'] === 'failed' ? $result : null);
        $reason = $failing['reason'] ?? null;
        $existing['reason'] = \is_string($reason) ? $reason : "{$existing['status']} in one run, {$result['status']} in another";
        $existing['status'] = 'failed';
    }
    $passes = \array_values(\array_unique([...\passesOf($existing), ...\passesOf($result)]));
    \sort($passes);
    $existing['pass'] = $passes;
    $leftOut = [
        ...(\is_array($existing['notApplicable'] ?? null) ? $existing['notApplicable'] : []),
        ...(\is_array($result['notApplicable'] ?? null) ? $result['notApplicable'] : []),
    ];
    if ($leftOut !== []) {
        $existing['notApplicable'] = $leftOut;
    }
    $merged[$key] = $existing;
}
$document['results'] = $merged;
\file_put_contents($arguments[3], \json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
