<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * Drives the conformance repository's central observation checker: one persistent Python process for the PHPUnit
 * suite's many single observations, and the command-line checker for a whole results document.
 */
final class Checker
{
    private const string FORMAT = 'also-asked-observations/1';

    private const string BRIDGE = <<<'PY'
        import json
        import sys
        from pathlib import Path

        sys.path.insert(0, sys.argv[1])
        from tools import check_observations, checker_vectors
        from tools.common import load_json

        manifest = load_json(Path(sys.argv[2]))
        for line in sys.stdin:
            request = json.loads(line)
            operation = request["op"]
            if operation == "document":
                answer = check_observations.check_document(request["document"], manifest, "php")
            elif operation == "scenario":
                answer = check_observations.result_for_scenario(
                    request["scenario"], request["observation"], language="php"
                )
            elif operation == "vectors":
                answer = checker_vectors.check()
            else:
                raise ValueError(f"unknown checker operation {operation!r}")
            print(json.dumps(answer), flush=True)
        PY;

    /** @var null|resource */
    private static mixed $process = null;

    /** @var array<int, resource> */
    private static array $pipes = [];

    private static string $errorFile = '';

    private function __construct() {}

    /**
     * Return the result entry for one raw scenario or vector observation, by its results key.
     *
     * @param array<string, mixed> $observation
     *
     * @return array<string, mixed>
     */
    public static function result(string $key, array $observation): array
    {
        $checked = self::request([
            'op' => 'document',
            'document' => ['format' => self::FORMAT, 'observations' => [$key => $observation]],
        ]);
        $results = \is_array($checked['results'] ?? null) ? $checked['results'] : [];
        $result = $results[$key] ?? null;
        if (!\is_array($result)) {
            throw new \RuntimeException("The central checker gave no result for {$key}");
        }

        return $result;
    }

    /**
     * Return the result entry for one observation against a scenario PHPUnit hands over itself.
     *
     * @param array<string, mixed> $scenario
     * @param array<string, mixed> $observation
     *
     * @return array<string, mixed>
     */
    public static function resultForScenario(array $scenario, array $observation): array
    {
        $result = self::request(['op' => 'scenario', 'scenario' => $scenario, 'observation' => $observation]);
        if (!\is_array($result)) {
            throw new \RuntimeException('The central checker gave no scenario result');
        }

        return $result;
    }

    /**
     * The problems the central checker's reference matcher finds in the checker vectors.
     *
     * @return list<string>
     */
    public static function checkerVectorProblems(): array
    {
        $problems = self::request(['op' => 'vectors']);
        if (!\is_array($problems)) {
            throw new \RuntimeException('The central checker gave no checker-vector problems');
        }

        $out = [];
        foreach ($problems as $problem) {
            $out[] = \is_scalar($problem) ? (string) $problem : '';
        }

        return $out;
    }

    /**
     * Write an observations document and check it into the results document with the central command-line checker.
     *
     * When an output path is given the checker writes the results document there; otherwise the results document is
     * returned from its standard output. The observations document is written beside the results or to a temporary
     * file.
     *
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    public static function checkDocument(array $document, ?string $observationsPath = null, ?string $outputPath = null): array
    {
        $temporary = $observationsPath === null;
        $path = $observationsPath ?? self::temporaryPath('observations');
        self::writeJson($path, $document);
        $stderr = self::temporaryPath('stderr');
        $command = ['python3', Support::root().'/tools/check_observations.py', $path, '--language', 'php'];
        if ($outputPath !== null) {
            if (!\is_dir(\dirname($outputPath))) {
                \mkdir(\dirname($outputPath), 0o777, true);
            }
            \array_push($command, '--output', $outputPath);
        }
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $stderr, 'w'],
        ];
        $process = \proc_open($command, $descriptors, $pipes);
        if (!\is_resource($process)) {
            throw new \RuntimeException("The central checker didn't start");
        }
        $stdout = \stream_get_contents($pipes[1]);
        \fclose($pipes[1]);
        $status = \proc_close($process);
        $errorText = \is_file($stderr) ? \trim((string) \file_get_contents($stderr)) : '';
        @\unlink($stderr);
        if ($temporary) {
            @\unlink($path);
        }
        if ($status !== 0 && $status !== 1) {
            throw new \RuntimeException("The central checker failed: {$errorText}");
        }
        if ($outputPath !== null) {
            $text = \is_file($outputPath) ? \file_get_contents($outputPath) : false;
            if (!\is_string($text)) {
                throw new \RuntimeException("The central checker wrote no results document: {$errorText}");
            }
        } else {
            if (!\is_string($stdout) || \trim($stdout) === '') {
                throw new \RuntimeException("The central checker wrote no results document: {$errorText}");
            }
            $text = $stdout;
        }
        $checked = \json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($checked)) {
            throw new \RuntimeException('The central checker wrote no results document');
        }

        return $checked;
    }

    /**
     * @param array<string, mixed> $request
     */
    private static function request(array $request): mixed
    {
        self::start();
        $line = \json_encode($request, JSON_THROW_ON_ERROR);
        \fwrite(self::$pipes[0], $line."\n");
        $answer = \fgets(self::$pipes[1]);
        if (!\is_string($answer)) {
            $error = self::$errorFile !== '' && \is_file(self::$errorFile) ? \trim((string) \file_get_contents(self::$errorFile)) : '';
            self::close();

            throw new \RuntimeException("The central checker exited: {$error}");
        }

        return \json_decode($answer, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function start(): void
    {
        if (\is_resource(self::$process)) {
            return;
        }
        self::$errorFile = self::temporaryPath('error');
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', self::$errorFile, 'w'],
        ];
        $process = \proc_open(
            ['python3', '-u', '-c', self::BRIDGE, Support::root(), Support::root().'/scenarios/manifest.json'],
            $descriptors,
            $pipes,
        );
        if (!\is_resource($process)) {
            throw new \RuntimeException("The central checker didn't start");
        }
        self::$process = $process;
        self::$pipes = $pipes;
        \register_shutdown_function(static function (): void {
            self::close();
        });
    }

    private static function close(): void
    {
        if (\is_resource(self::$process)) {
            foreach (self::$pipes as $pipe) {
                if (\is_resource($pipe)) {
                    \fclose($pipe);
                }
            }
            \proc_close(self::$process);
            self::$process = null;
            self::$pipes = [];
        }
        if (self::$errorFile !== '' && \is_file(self::$errorFile)) {
            @\unlink(self::$errorFile);
            self::$errorFile = '';
        }
    }

    private static function temporaryPath(string $label): string
    {
        $path = \tempnam(\sys_get_temp_dir(), "alsoasked-checker-{$label}-");
        if ($path === false) {
            throw new \RuntimeException('No temporary file for the central checker');
        }

        return $path;
    }

    /**
     * @param array<string, mixed> $document
     */
    private static function writeJson(string $path, array $document): void
    {
        if (!\is_dir(\dirname($path))) {
            \mkdir(\dirname($path), 0o777, true);
        }
        \file_put_contents($path, \json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    }
}
