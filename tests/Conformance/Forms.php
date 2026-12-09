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
    public static function of(object $value): array
    {
        $forms = [];
        for ($link = $value; $link instanceof \Throwable; $link = $link->getPrevious()) {
            self::dropHarnessFrames($link);
        }
        for ($item = $value; $item !== null; $item = $item instanceof \Throwable ? $item->getPrevious() : null) {
            $class = $item::class;
            if ($item instanceof \Throwable) {
                self::dropHarnessFrames($item);
            }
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
        }

        return $forms;
    }

    /**
     * The name of the first form of the value that holds one of the secrets, or null.
     *
     * @param list<string> $secrets
     */
    public static function leak(object $value, array $secrets): ?string
    {
        foreach (self::of($value) as $name => $text) {
            foreach ($secrets as $secret) {
                if ($secret !== '' && \str_contains($text, $secret)) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * Cuts the trace at the Fiber the runner started: the frames below belong to the test runner, whose arguments
     * (PHPUnit's objects) would make every debug form megabytes long and hold nothing of the SDK's.
     */
    private static function dropHarnessFrames(\Throwable $error): void
    {
        $trace = $error->getTrace();
        foreach ($trace as $index => $frame) {
            if (($frame['class'] ?? null) === \Fiber::class && $frame['function'] === 'start') {
                $property = new \ReflectionProperty($error instanceof \Exception ? \Exception::class : \Error::class, 'trace');
                $property->setValue($error, \array_slice($trace, 0, $index + 1));

                return;
            }
        }
    }
}
