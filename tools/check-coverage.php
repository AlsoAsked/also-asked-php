<?php

declare(strict_types=1);

/*
 * Checks PHPUnit Clover reports against the coverage floors of plan section 4.1: 90 % of the statements of the shipped
 * library (the generated Language and Region enums left out) and 100 % of the webhook, retry, error and body files.
 * With several reports (the highest and the lowest dependencies, which run different Guzzle branches), a statement
 * counts as covered when any report ran it.
 *
 *     php tools/check-coverage.php build/clover.xml [build/clover-lowest.xml]
 */

const TOTAL_FLOOR = 90.0;

/**
 * The webhook, retry, error and body files, each held to 100 %: a path is a file of src/, or a directory when it ends
 * in a slash. Any exclusion in them is a `@codeCoverageIgnore` with its reason.
 */
const CRITICAL = [
    'Webhooks.php',
    'Testing/WebhookSigner.php',
    'Exception/',
    'Internal/Operation/WebhookVerifier.php',
    'Internal/Retry/Policy.php',
    'Internal/Retry/Requester.php',
    'Internal/Error/ErrorFactory.php',
    'Internal/Error/Messages.php',
    'Internal/Operation/ResponseReader.php',
    'Internal/Http/BodyReader.php',
    'Internal/Http/Response.php',
    'Internal/Retry/AttemptLog.php',
    'Internal/Operation/SearchState.php',
    'Internal/Operation/SearchLifecycle.php',
    'Internal/Retry/Limits.php',
    'Internal/Time/Deadlines.php',
    'Internal/Operation/History.php',
    'Internal/Retry/CallSpec.php',
];

/** Files outside the library's behaviour: generated constants. */
const EXCLUDED = ['Enum/Language.php', 'Enum/Region.php'];

$reports = [];
foreach (\array_slice(\is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1) as $argument) {
    if (\is_string($argument)) {
        $reports[] = $argument;
    }
}
if ($reports === []) {
    \fwrite(STDERR, "usage: php tools/check-coverage.php <clover.xml>...\n");

    exit(2);
}

/** @var array<string, array<int, int>> $counts the hits of each statement line of each file of src/ */
$counts = [];

/** @var array<string, string> $paths the path each file had in a report, to read its source */
$paths = [];
foreach ($reports as $report) {
    $dom = new DOMDocument();
    if ($report === '' || !\is_file($report) || !$dom->load($report)) {
        \fwrite(STDERR, "Can't read {$report}\n");

        exit(2);
    }
    $xpath = new DOMXPath($dom);
    $files = $xpath->query('//file');
    foreach ($files === false ? [] : $files as $file) {
        if (!$file instanceof DOMElement) {
            continue;
        }
        $name = $file->getAttribute('name');
        $position = \strpos($name, '/src/');
        $relative = $position === false ? $name : \substr($name, $position + 5);
        if (\in_array($relative, EXCLUDED, true)) {
            continue;
        }
        $paths[$relative] = $name;
        $counts[$relative] ??= [];
        $lines = $xpath->query('line[@type="stmt"]', $file);
        foreach ($lines === false ? [] : $lines as $line) {
            if ($line instanceof DOMElement) {
                $number = (int) $line->getAttribute('num');
                $counts[$relative][$number] = \max($counts[$relative][$number] ?? 0, (int) $line->getAttribute('count'));
            }
        }
    }
}

$statements = 0;
$covered = 0;
$problems = [];
$critical = [];
foreach ($counts as $relative => $lines) {
    // A private empty constructor of a utility class can't run, so it doesn't count against the critical files.
    $path = $paths[$relative] ?? '';
    $source = $path !== '' && \is_file($path) ? \file($path, FILE_IGNORE_NEW_LINES) : false;
    $missed = 0;
    foreach ($lines as $number => $count) {
        ++$statements;
        if ($count > 0) {
            ++$covered;

            continue;
        }
        $text = $source === false ? '' : ($source[$number - 1] ?? '');
        if (!\str_contains($text, 'private function __construct() {}')) {
            ++$missed;
        }
    }
    foreach (CRITICAL as $path) {
        if ($relative === $path || (\str_ends_with($path, '/') && \str_starts_with($relative, $path))) {
            $critical[$path] = true;
            if ($missed > 0) {
                $problems[] = \sprintf('%s misses %d statements; the webhook, retry, error and body files need all of them', $relative, $missed);
            }
        }
    }
}
foreach (CRITICAL as $path) {
    if (!isset($critical[$path])) {
        $problems[] = "The critical path {$path} matches no file of src/ in the reports";
    }
}
$percent = $statements === 0 ? 0.0 : $covered / $statements * 100;
\printf("Statement coverage of src/: %.1f %% (%d of %d)\n", $percent, $covered, $statements);
if ($percent < TOTAL_FLOOR) {
    $problems[] = \sprintf('coverage %.1f %% is below the %.0f %% floor', $percent, TOTAL_FLOOR);
}
foreach ($problems as $problem) {
    \fwrite(STDERR, $problem."\n");
}

exit($problems === [] ? 0 : 1);
