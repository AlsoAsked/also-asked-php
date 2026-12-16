<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * The SDK's serialisation round trip of an error: the concept fields that remain non-null, for the central checker's
 * `serialisedKeeps` and `serialisedDrops` expectations.
 */
final class ErrorForms
{
    private function __construct() {}

    /**
     * The non-null concept fields after PHP's `unserialize(serialize())` round trip, with `cause` when the restored
     * error kept a previous exception.
     *
     * @return list<string>
     */
    public static function serialisedFields(\Throwable $error): array
    {
        try {
            $restored = \unserialize(\serialize($error));
        } catch (\Throwable) {
            return [];
        }
        if (!$restored instanceof \Throwable) {
            return [];
        }
        $fields = Normaliser::error($restored);
        if ($restored->getPrevious() !== null) {
            $fields['cause'] = $restored->getPrevious()->getMessage();
        }

        $out = [];
        foreach ($fields as $name => $value) {
            if ($value !== null) {
                $out[] = (string) $name;
            }
        }

        return $out;
    }
}
