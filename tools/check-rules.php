<?php

declare(strict_types=1);

/**
 * Tests the three PHPStan rules of tools/src/PHPStan on the fixtures of tools/rule-fixtures.
 *
 * Each fixture directory belongs to one rule and holds files whose first lines are `// expect: <text>`, one for each
 * error the rule must report (the text is part of the message). A file with none must produce no error. PHPStan runs
 * once per rule with only that rule registered, so the errors can't come from another rule.
 *
 * Usage: php tools/check-rules.php
 */
const RULES = [
    'wall-clock' => 'AlsoAsked\Tooling\PHPStan\WallClockConstructorRule',
    'doc-summary' => 'AlsoAsked\Tooling\PHPStan\DocSummaryRule',
    'method-shape' => 'AlsoAsked\Tooling\PHPStan\InternalMethodShapeRule',
];

$root = \dirname(__DIR__);
$problems = [];
foreach (RULES as $directory => $rule) {
    $cases = $root.'/tools/rule-fixtures/'.$directory;
    $config = \sys_get_temp_dir().'/rule-test-'.$directory.'.neon';
    \file_put_contents($config, \implode("\n", [
        'parameters:',
        '    level: 0',
        '    paths:',
        '        - '.$cases,
        '    bootstrapFiles:',
        '        - '.$root.'/vendor/autoload.php',
        'rules:',
        '    - '.$rule,
        '',
    ]));
    $command = \sprintf(
        '%s analyse -c %s --error-format=json --no-progress --memory-limit=1G 2>&1',
        \escapeshellarg($root.'/tools/vendor/bin/phpstan'),
        \escapeshellarg($config),
    );
    $output = (string) \shell_exec('cd '.\escapeshellarg($root).' && '.$command);
    $report = \json_decode($output, true);
    if (!\is_array($report) || !\is_array($report['files'] ?? null)) {
        $problems[] = "{$directory}: PHPStan gave no report: ".\substr($output, 0, 400);

        continue;
    }

    $actual = [];
    foreach ($report['files'] as $path => $file) {
        foreach ($file['messages'] as $message) {
            $actual[\basename((string) $path)][] = (string) $message['message'];
        }
    }
    foreach (\glob($cases.'/*.php') ?: [] as $path) {
        $name = \basename($path);
        \preg_match_all('~^// expect: (.+)$~m', (string) \file_get_contents($path), $found);
        $expected = $found[1];
        $messages = $actual[$name] ?? [];
        foreach ($expected as $text) {
            $index = \array_find_key($messages, static fn (string $message): bool => \str_contains($message, $text));
            if ($index === null) {
                $problems[] = "{$directory}/{$name}: no error contains '{$text}'";
            } else {
                unset($messages[$index]);
            }
        }
        foreach ($messages as $message) {
            $problems[] = "{$directory}/{$name}: unexpected error '{$message}'";
        }
    }
}

if ($problems !== []) {
    \fwrite(STDERR, \implode("\n", $problems)."\n");

    exit(1);
}
\fwrite(STDOUT, "The PHPStan rules report what their fixtures expect.\n");
