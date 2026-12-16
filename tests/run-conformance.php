<?php

declare(strict_types=1);

/*
 * Runs the conformance scenarios against the SDK, dumps the raw observations and writes the results file of
 * CONTRACT.md ("Runners") through the conformance repository's central observation checker.
 *
 *     php tests/run-conformance.php --mode=in-process [--filter=text] [--output=build/results.json]
 *     php tests/run-conformance.php --mode=socket --http=guzzle-curl
 *
 * It exits 1 when a scenario fails that should pass, or passes that should fail (a negative control).
 */

use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Tests\Conformance\Checker;
use AlsoAsked\Api\Tests\Conformance\MockServer;
use AlsoAsked\Api\Tests\Conformance\Runner;
use AlsoAsked\Api\Tests\Conformance\Support;

require \dirname(__DIR__).'/vendor/autoload.php';

// The scenarios hold large bodies in memory; PHPUnit raises the limit the same way (phpunit.xml.dist).
\ini_set('memory_limit', '1G');

$options = \getopt('', ['mode:', 'http::', 'filter::', 'output::', 'sdk-version::', 'print:']);
if (isset($options['print'])) {
    // The values the results check needs: `--print=version` and `--print=contract`.
    \fwrite(STDOUT, ($options['print'] === 'contract' ? Support::contractTag() : Defaults::VERSION)."\n");

    exit(0);
}
$mode = \is_string($options['mode'] ?? null) ? $options['mode'] : 'in-process';
$http = \is_string($options['http'] ?? null) ? $options['http'] : 'guzzle-curl';
$filter = \is_string($options['filter'] ?? null) ? $options['filter'] : null;
$socket = $mode === 'socket';

$server = null;
if ($socket) {
    $server = new MockServer();
    $server->start();
}

$observations = [];
$results = [];

try {
    if (!$socket) {
        foreach (Support::vectorNames() as $name) {
            if ($filter !== null && !\str_contains("webhook-vector/{$name}", $filter)) {
                continue;
            }

            try {
                $observations["webhook-vector/{$name}"] = Runner::observeVector($name);
            } catch (Throwable $error) {
                $results["webhook-vector/{$name}"] = ['status' => 'failed', 'reason' => $error::class.': '.$error->getMessage(), 'pass' => ['in-process']];
            }
        }
    }
    foreach (Support::phpScenarios() as $item) {
        $tags = $item['entry']['tags'];
        $key = $item['id'].($item['case'] !== null ? '#'.$item['case'] : '');
        if ($filter !== null && !\str_contains($key, $filter)) {
            continue;
        }
        if ($socket && (\in_array('in-process', $tags, true) || \in_array('local', $tags, true))) {
            continue;
        }
        if (!$socket && \in_array('wire-only', $tags, true)) {
            continue;
        }

        try {
            $leftOut = Runner::leftOut($item['id'], $item['case'], $socket, $http);
            if ($leftOut !== null) {
                $results[$key] = $leftOut;

                continue;
            }
            $observations[$key] = Runner::observe($item['id'], $item['case'], $socket, $server, $http);
        } catch (Throwable $error) {
            $results[$key] = ['status' => 'failed', 'reason' => $error::class.': '.$error->getMessage().' at '.$error->getFile().':'.$error->getLine(), 'pass' => [$socket ? 'socket' : 'in-process']];
        }
    }
} finally {
    $server?->stop();
}

$document = [
    'format' => 'also-asked-observations/1',
    'sdk' => 'php',
    'sdkVersion' => \is_string($options['sdk-version'] ?? null) ? $options['sdk-version'] : Defaults::VERSION,
    'contract' => Support::contractTag(),
    'contractCommit' => Support::contractCommit(),
    'runtime' => 'PHP '.PHP_VERSION,
    'mode' => $mode,
    'client' => 'sync',
    'observations' => $observations,
];
$output = $options['output'] ?? null;
$observationsPath = null;
if (\is_string($output)) {
    $directory = \dirname($output);
    if (!\is_dir($directory)) {
        \mkdir($directory, 0o777, true);
    }
    $observationsPath = $directory.'/observations-'.$mode.($socket ? '-'.$http : '').'.json';
}
$checked = Checker::checkDocument($document, $observationsPath, \is_string($output) ? $output : null);

/** @var array<string, array<string, mixed>> $final */
$final = [];
$checkedResults = $checked['results'] ?? null;
foreach ([\is_array($checkedResults) ? $checkedResults : [], $results] as $part) {
    foreach ($part as $key => $result) {
        if (\is_array($result)) {
            $final[(string) $key] = $result;
        }
    }
}
if ($socket) {
    foreach ($final as $key => $result) {
        if (isset($result['note']) && \is_string($result['note'])) {
            $final[$key]['note'] = $result['note']." by {$http}";
        }
    }
}
$checked['results'] = $final;

$unexpected = [];
foreach ($final as $key => $result) {
    $control = \str_starts_with($key, 'controls/');
    $status = $result['status'] ?? null;
    if ($status !== 'not-applicable' && ($status === 'failed') !== $control) {
        $reason = $result['reason'] ?? null;
        $unexpected[$key] = \is_string($reason) ? $reason : 'a negative control passed';
    }
}
if (\is_string($output)) {
    \file_put_contents($output, \json_encode($checked, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}

\fwrite(STDOUT, \count($final).' results, '.\count($unexpected)." unexpected\n");
foreach ($final as $key => $result) {
    if (isset($result['note']) && \is_string($result['note'])) {
        \fwrite(STDOUT, "{$key}: {$result['note']}\n");
    }
}
foreach ($unexpected as $key => $reason) {
    \fwrite(STDOUT, "{$key}: {$reason}\n");
}

exit($unexpected === [] ? 0 : 1);
