<?php

declare(strict_types=1);

/*
 * Checks a PHPUnit Clover report against the coverage floors: 90 % of the statements of the shipped library (the
 * generated Language and Region enums left out) and 100 % of the webhook, retry and error files.
 *
 *     php tools/check-coverage.php build/clover.xml
 */

const TOTAL_FLOOR = 90.0;

/**
 * The webhook, retry and error files, each held to 100 %: a path is a file of src/, or a directory when it ends in a
 * slash.
 */
const CRITICAL = [
    'Webhooks.php',
    'Testing/WebhookSigner.php',
    'Internal/Operation/WebhookVerifier.php',
    'Internal/Decode/WebhookEventHydrator.php',
    'Internal/Decode/WebhookV1Normaliser.php',
    'Internal/Retry/',
    'Internal/Error/',
    'Exception/',
];

/** Files outside the library's behaviour: generated constants. */
const EXCLUDED = ['Enum/Language.php', 'Enum/Region.php'];

$arguments = \is_array($_SERVER['argv'] ?? null) ? \array_values(\array_filter($_SERVER['argv'], \is_string(...))) : [];
if (\count($arguments) !== 2) {
    \fwrite(STDERR, "usage: php tools/check-coverage.php <clover.xml>\n");

    exit(2);
}

$report = $arguments[1];
$dom = new DOMDocument();
if ($report === '' || !\is_file($report) || !$dom->load($report)) {
    \fwrite(STDERR, "Can't read {$report}\n");

    exit(2);
}

/** @var array<string, array<int, int>> $counts the hits of each statement line of each file of src/ */
$counts = [];

/** @var array<string, string> $paths the path each file had in the report, to read its source */
$paths = [];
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
    $counts[$relative] = [];
    $lines = $xpath->query('line[@type="stmt"]', $file);
    foreach ($lines === false ? [] : $lines as $line) {
        if ($line instanceof DOMElement) {
            $counts[$relative][(int) $line->getAttribute('num')] = (int) $line->getAttribute('count');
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
    foreach (CRITICAL as $criticalPath) {
        if ($relative === $criticalPath || (\str_ends_with($criticalPath, '/') && \str_starts_with($relative, $criticalPath))) {
            $critical[$criticalPath] = true;
            if ($missed > 0) {
                $problems[] = \sprintf('%s misses %d statements; the webhook, retry and error files need all of them', $relative, $missed);
            }
        }
    }
}
foreach (CRITICAL as $criticalPath) {
    if (!isset($critical[$criticalPath])) {
        $problems[] = "The critical path {$criticalPath} matches no file of src/ in the report";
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
