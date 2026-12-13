<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * Judges the vectors of `scenarios/checker-vectors.json` with the runner's own matchers (CONTRACT.md, "Checker
 * vectors"), the one per key that a scenario's expectation of that key goes through.
 */
final class CheckerVectors
{
    /** The keys no scenario can state in this corpus, so the runner has no matcher for them. */
    public const UNREACHABLE = ['hasCause', 'serialisedKeeps', 'serialisedDrops', 'searchInputsOmit'];

    private function __construct() {}

    /**
     * The ids of the vectors the runner has a matcher for.
     *
     * @return list<string>
     */
    public static function ids(): array
    {
        $ids = [];
        foreach (self::vectors() as $vector) {
            if (!\in_array($vector['key'], self::UNREACHABLE, true)) {
                $ids[] = $vector['id'];
            }
        }

        return $ids;
    }

    /**
     * Whether the vector must fail, and what the runner's matcher says about its observed value.
     *
     * @return array{mustFail: bool, failures: list<string>}
     */
    public static function judge(string $id): array
    {
        foreach (self::vectors() as $vector) {
            if ($vector['id'] === $id) {
                return ['mustFail' => $vector['mustFail'], 'failures' => self::failures($vector)];
            }
        }

        throw new \InvalidArgumentException("No checker vector {$id}");
    }

    /**
     * Whether the scenario schema names a key that the runner has no matcher for.
     */
    public static function schemaNames(string $key): bool
    {
        return \str_contains((string) \file_get_contents(Support::root().'/scenarios/schema/scenario.schema.json'), "\"{$key}\"");
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function vectors(): array
    {
        return Support::json(Support::root().'/scenarios/checker-vectors.json')['vectors'];
    }

    /**
     * @param array<string, mixed> $vector
     *
     * @return list<string>
     */
    private static function failures(array $vector): array
    {
        $expect = $vector['expect'];
        $actual = $vector['actual'];
        $strings = $actual['strings'] ?? [];
        $failures = [];
        foreach ($expect as $key => $wanted) {
            $failures = [...$failures, ...match ($key) {
                'secretsAbsent' => self::leak($strings, $vector['secrets'] ?? []),
                'stringFormsOmit' => self::shown($strings, $wanted),
                'messageNotContains' => self::messageProblems((string) ($actual['message'] ?? ''), $wanted),
                'exactlyOnce' => ScriptedTransport::exactlyOnceProblems($wanted, self::headerMap($actual['headers'] ?? [])),
                'uuid4' => self::uuid4Problems($wanted, $actual['headers'] ?? []),
                'replayed' => Normaliser::match($actual['meta']['replayed'] ?? null, $wanted) ? [] : ['meta.replayed mismatch'],
                'requestIds' => Normaliser::match($actual['requestIds'] ?? null, $wanted) ? [] : ['requestIds differ'],
                'match' => Normaliser::missing($actual['value'] ?? null, $wanted, 'match'),
                default => self::unknownProblems($expect),
            }];
        }

        return $failures;
    }

    /**
     * @param list<string> $strings
     * @param list<string> $secrets
     *
     * @return list<string>
     */
    private static function leak(array $strings, array $secrets): array
    {
        $leak = Forms::leakIn($strings, $secrets);

        return $leak === null ? [] : ["secretsAbsent: a secret appears in {$leak}"];
    }

    /**
     * @param list<string> $strings
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private static function shown(array $strings, array $texts): array
    {
        $forms = [];
        foreach ($strings as $index => $string) {
            $forms["form{$index} string"] = $string;
        }
        $failures = [];
        foreach ($texts as $text) {
            $form = Forms::showing($forms, $text);
            if ($form !== null) {
                $failures[] = "stringFormsOmit {$text} appears in {$form}";
            }
        }

        return $failures;
    }

    /**
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private static function messageProblems(string $message, array $texts): array
    {
        return self::strings((new \ReflectionMethod(Runner::class, 'checkOutcome'))->invoke(
            null,
            'step',
            new \RuntimeException($message),
            ['error' => ['class' => \RuntimeException::class, 'messageNotContains' => $texts]],
            ['client' => ['apiKey' => 'unused']],
        ));
    }

    /**
     * @param list<array{string, string}> $headers
     *
     * @return list<string>
     */
    private static function uuid4Problems(string $name, array $headers): array
    {
        $values = \array_values(\array_filter($headers, static fn (array $header): bool => \strcasecmp($header[0], $name) === 0));
        if (\count($values) !== 1) {
            return ["{$name} is sent ".\count($values).' times'];
        }

        return self::strings((new \ReflectionMethod(ScriptedTransport::class, 'headerProblems'))->invoke(null, $name, $values[0][1], ['$uuid4' => true]));
    }

    /**
     * @param array<string, mixed> $expect
     *
     * @return list<string>
     */
    private static function unknownProblems(array $expect): array
    {
        return self::strings((new \ReflectionMethod(Runner::class, 'unknownExpectations'))->invoke(null, ['steps' => ['step' => $expect]]));
    }

    /**
     * @param list<array{string, string}> $pairs
     *
     * @return array<string, string>
     */
    private static function headerMap(array $pairs): array
    {
        $map = [];
        foreach ($pairs as [$name, $value]) {
            $map[$name] = $value;
        }

        return $map;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $failures): array
    {
        return \is_array($failures) ? \array_values(\array_map(static fn (mixed $failure): string => \is_scalar($failure) ? (string) $failure : '', $failures)) : [];
    }
}
