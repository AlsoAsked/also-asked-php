<?php

declare(strict_types=1);

/*
 * Checks a PHPUnit Clover report against the coverage floors of plan section 4.1: 90 % of the statements of the shipped
 * library (the generated Language and Region enums left out) and 100 % of the webhook, retry and error files.
 *
 *     php tools/check-coverage.php build/clover.xml
 */

const TOTAL_FLOOR = 90.0;

/** The webhook, retry and error files, each held to 100 %. */
const CRITICAL = [
    'Internal/WebhookVerifier.php',
    'Internal/Policy.php',
    'Internal/Requester.php',
    'Internal/ErrorFactory.php',
    'Internal/Messages.php',
    'Internal/SearchFlow.php',
];

/** Files outside the library's behaviour: generated constants. */
const EXCLUDED = ['Enum/Language.php', 'Enum/Region.php'];

$report = $argv[1] ?? null;
if (!\is_string($report) || $report === '' || !\is_file($report)) {
    \fwrite(STDERR, "usage: php tools/check-coverage.php <clover.xml>\n");

    exit(2);
}
$dom = new DOMDocument();
if (!$dom->load($report)) {
    \fwrite(STDERR, "Can't read {$report}\n");

    exit(2);
}
$xpath = new DOMXPath($dom);

$statements = 0;
$covered = 0;
$problems = [];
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
    $metricNodes = $xpath->query('metrics', $file);
    $metrics = $metricNodes === false ? null : $metricNodes->item(0);
    if (!$metrics instanceof DOMElement) {
        continue;
    }
    $fileStatements = (int) $metrics->getAttribute('statements');
    $fileCovered = (int) $metrics->getAttribute('coveredstatements');
    $statements += $fileStatements;
    $covered += $fileCovered;
    if (\in_array($relative, CRITICAL, true) && $fileCovered < $fileStatements) {
        $problems[] = \sprintf('%s is at %d of %d statements; the webhook, retry and error files need all of them', $relative, $fileCovered, $fileStatements);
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
