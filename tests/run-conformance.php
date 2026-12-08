<?php

declare(strict_types=1);

/*
 * Runs the conformance scenarios against the SDK and writes the results file of CONTRACT.md ("Runners").
 *
 *     php tests/run-conformance.php --mode=in-process [--filter=text] [--output=build/results.json]
 *     php tests/run-conformance.php --mode=socket --http=guzzle-curl
 *
 * It exits 1 when a scenario fails that should pass, or passes that should fail (a negative control).
 */

use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Tests\Conformance\MockServer;
use AlsoAsked\Api\Tests\Conformance\Runner;
use AlsoAsked\Api\Tests\Conformance\Support;

require \dirname(__DIR__).'/vendor/autoload.php';

// The scenarios hold large bodies in memory; PHPUnit raises the limit the same way (phpunit.xml.dist).
\ini_set('memory_limit', '1G');

$options = \getopt('', ['mode:', 'http::', 'filter::', 'output::', 'sdk-version::']);
$mode = $options['mode'] ?? 'in-process';
$http = $options['http'] ?? 'guzzle-curl';
$filter = $options['filter'] ?? null;
$socket = $mode === 'socket';

$server = null;
if ($socket) {
    $server = new MockServer();
    $server->start();
}

$results = [];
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
        $result = Runner::run($item['id'], $item['case'], $socket, $server, $http);
    } catch (Throwable $error) {
        $result = ['status' => 'failed', 'reason' => $error::class.': '.$error->getMessage().' at '.$error->getFile().':'.$error->getLine(), 'pass' => [$socket ? 'socket' : 'in-process']];
    }
    $results[$key] = $result;
}
$server?->stop();

$unexpected = [];
foreach ($results as $key => $result) {
    $control = \str_starts_with($key, 'controls/');
    if ($result['status'] !== 'not-applicable' && ($result['status'] === 'failed') !== $control) {
        $unexpected[$key] = $result['reason'] ?? 'a negative control passed';
    }
}

$output = $options['output'] ?? null;
if (\is_string($output)) {
    $contract = \trim((string) \shell_exec('git -C '.\escapeshellarg(Support::root()).' describe --tags --always 2>/dev/null'));
    $commit = \trim((string) \shell_exec('git -C '.\escapeshellarg(Support::root()).' rev-parse HEAD 2>/dev/null'));
    $document = [
        'sdk' => 'php',
        'sdkVersion' => $options['sdk-version'] ?? Defaults::VERSION,
        'contract' => $contract,
        'contractCommit' => $commit,
        'runtime' => 'PHP '.PHP_VERSION,
        'results' => $results,
    ];
    if (!\is_dir(\dirname($output))) {
        \mkdir(\dirname($output), 0o777, true);
    }
    \file_put_contents($output, \json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}

\fwrite(STDOUT, \count($results).' results, '.\count($unexpected)." unexpected\n");
foreach ($unexpected as $key => $reason) {
    \fwrite(STDOUT, "{$key}: {$reason}\n");
}

exit($unexpected === [] ? 0 : 1);
