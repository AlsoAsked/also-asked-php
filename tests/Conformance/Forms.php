<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * Every string, debug, JSON and serialised form of a value that the contract's secret rule covers, and of each
 * exception in its previous chain: `(string)`, `print_r`, `var_dump`, `var_export`, `json_encode`, `serialize` and, for
 * an exception, its trace and the trace's arguments.
 */
final class Forms
{
    private function __construct() {}

    /**
     * @return array<string, string> the form's name, with the class it came from, and its text
     */
    public static function of(mixed $value): array
    {
        $forms = [];
        self::trimThrowables($value, new \SplObjectStorage());
        if (!\is_object($value)) {
            return self::formsOf($value, \get_debug_type($value));
        }
        for ($item = $value; $item !== null; $item = $item instanceof \Throwable ? $item->getPrevious() : null) {
            $class = $item::class;
            if ($item instanceof \Throwable) {
                self::dropHarnessFrames($item);
            }
            $forms = [...$forms, ...self::formsOf($item, $class)];
        }

        return $forms;
    }

    /**
     * The name of the first form of the value that holds one of the secrets, or null.
     *
     * @param list<string> $secrets
     */
    public static function leak(mixed $value, array $secrets): ?string
    {
        return self::leakIn(self::of($value), $secrets);
    }

    /**
     * The name of the first text that holds one of the secrets as given or trimmed of whitespace, or null: a key
     * without its trailing newline is a leak too.
     *
     * @param array<array-key, string> $texts
     * @param list<string> $secrets
     */
    public static function leakIn(array $texts, array $secrets): ?string
    {
        $forms = \array_unique([...$secrets, ...\array_map(\trim(...), $secrets)]);
        foreach ($texts as $name => $text) {
            foreach ($forms as $secret) {
                if ($secret !== '' && \str_contains($text, $secret)) {
                    return (string) $name;
                }
            }
        }

        return null;
    }

    /**
     * The name of the first string or debug form that shows the text, or null.
     *
     * @param array<string, string> $forms
     */
    public static function showing(array $forms, string $text): ?string
    {
        foreach ($forms as $form => $shown) {
            if (\preg_match('/ (string|print_r|var_dump)$/', $form) === 1 && \str_contains($shown, $text)) {
                return $form;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private static function formsOf(mixed $item, string $class): array
    {
        $forms = [];
        $forms["{$class} print_r"] = \print_r($item, true);
        \ob_start();
        \var_dump($item);
        $forms["{$class} var_dump"] = (string) \ob_get_clean();
        // var_export warns about a circular reference in a trace and prints the rest.
        $forms["{$class} var_export"] = @\var_export($item, true);
        $forms["{$class} json_encode"] = (string) \json_encode($item, JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($item instanceof \Stringable) {
            $forms["{$class} string"] = (string) $item;
        }
        if ($item instanceof \Throwable) {
            $forms["{$class} trace json"] = (string) \json_encode($item->getTrace(), JSON_PARTIAL_OUTPUT_ON_ERROR);
            $forms["{$class} trace print_r"] = \print_r($item->getTrace(), true);
        }

        try {
            $forms["{$class} serialize"] = \serialize($item);
        } catch (\Throwable) {
            // A form that refuses to serialise holds nothing.
        }

        return $forms;
    }

    /**
     * Cuts the trace of every exception reachable from the value, the previous chain and the ones that the SDK's
     * objects hold (a transport failure kept in an attempt), as each was thrown under the test runner too.
     *
     * @param \SplObjectStorage<object, null> $seen
     */
    private static function trimThrowables(mixed $value, \SplObjectStorage $seen): void
    {
        if (\is_array($value)) {
            foreach ($value as $item) {
                self::trimThrowables($item, $seen);
            }

            return;
        }
        if (!\is_object($value) || isset($seen[$value])) {
            return;
        }
        $seen[$value] = null;
        if ($value instanceof \Throwable) {
            self::dropHarnessFrames($value);
        }
        foreach ((array) $value as $item) {
            self::trimThrowables($item, $seen);
        }
    }

    /**
     * Cuts the trace at the Fiber the runner started, or else where PHPUnit's frames begin: the frames below belong to
     * the test runner, whose arguments (PHPUnit's objects, with every result so far) would make every debug form
     * megabytes long and hold nothing of the SDK's. The arguments of the harness's own frames (the runner and its
     * scripted transport, which hold whole scenarios) go too; the SDK's frames keep theirs, the request the transport
     * was given among them.
     */
    private static function dropHarnessFrames(\Throwable $error): void
    {
        $trace = $error->getTrace();
        foreach ($trace as $index => $frame) {
            $class = (string) ($frame['class'] ?? '');
            $fiber = $class === \Fiber::class && $frame['function'] === 'start';
            if ($fiber || \str_starts_with($class, 'PHPUnit\\')) {
                $kept = \array_map(
                    static fn (array $item): array => \str_starts_with((string) ($item['class'] ?? ''), 'AlsoAsked\Api\Tests\\') ? \array_diff_key($item, ['args' => true]) : $item,
                    \array_slice($trace, 0, $fiber ? $index + 1 : $index),
                );
                $property = new \ReflectionProperty($error instanceof \Exception ? \Exception::class : \Error::class, 'trace');
                $property->setValue($error, $kept);

                return;
            }
        }
    }
}
