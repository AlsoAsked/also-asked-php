<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * The checks of an error's cause and serialised form: `hasCause`, `serialisedKeeps`, `serialisedDrops` and
 * `searchInputsOmit` (CONTRACT.md, "Scenario sources"). The runner feeds them the SDK's error, and CheckerVectors the
 * observed values of the checker vectors.
 */
final class ErrorForms
{
    /** The keys of an error expectation that these checks read. */
    public const KEYS = ['hasCause', 'serialisedKeeps', 'serialisedDrops', 'searchInputsOmit'];

    private function __construct() {}

    /**
     * What an error fails of the four keys an expectation states.
     *
     * @param array<string, mixed> $want the error expectation
     *
     * @return list<string>
     */
    public static function check(\Throwable $error, array $want): array
    {
        $failures = [];
        if (isset($want['hasCause'])) {
            \array_push($failures, ...self::hasCause((bool) $want['hasCause'], $error->getPrevious()));
        }
        if (isset($want['serialisedKeeps']) || isset($want['serialisedDrops'])) {
            $serialised = self::serialised($error);
            \array_push($failures, ...self::keeps($want['serialisedKeeps'] ?? [], $serialised));
            \array_push($failures, ...self::drops($want['serialisedDrops'] ?? [], $serialised));
        }
        if (isset($want['searchInputsOmit'])) {
            $inputs = \property_exists($error, 'searchInputs') ? (new \ReflectionProperty($error, 'searchInputs'))->getValue($error) : null;
            \array_push($failures, ...self::omits($want['searchInputsOmit'], self::plain($inputs)));
        }

        return $failures;
    }

    /**
     * @return list<string>
     */
    public static function hasCause(bool $wanted, mixed $cause): array
    {
        return $wanted && $cause === null ? ['hasCause: the error dropped its cause'] : [];
    }

    /**
     * @param list<string> $names
     * @param array<string, mixed> $serialised
     *
     * @return list<string>
     */
    public static function keeps(array $names, array $serialised): array
    {
        $lost = \array_values(\array_filter($names, static fn (string $name): bool => !\array_key_exists($name, $serialised)));

        return $lost === [] ? [] : ['serialisedKeeps: the serialised error lost '.\implode(', ', $lost)];
    }

    /**
     * @param list<string> $names
     * @param array<string, mixed> $serialised
     *
     * @return list<string>
     */
    public static function drops(array $names, array $serialised): array
    {
        $kept = \array_values(\array_filter($names, static fn (string $name): bool => \array_key_exists($name, $serialised)));

        return $kept === [] ? [] : ['serialisedDrops: the serialised error still holds '.\implode(', ', $kept)];
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    public static function omits(array $values, mixed $searchInputs): array
    {
        $text = (string) \json_encode($searchInputs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        foreach ($values as $value) {
            if (\str_contains($text, $value)) {
                return ['searchInputsOmit: searchInputs holds a value it must omit'];
            }
        }

        return [];
    }

    /**
     * The error after PHP's serialisation round trip, read by concept name with null fields left out, and its cause as
     * `cause`.
     *
     * @return array<string, mixed>
     */
    private static function serialised(\Throwable $error): array
    {
        try {
            $restored = \unserialize(\serialize($error));
        } catch (\Throwable $failure) {
            return ['serialize' => $failure::class];
        }
        if (!$restored instanceof \Throwable) {
            return [];
        }
        $form = \array_filter(Normaliser::error($restored), static fn (mixed $value): bool => $value !== null);
        if ($restored->getPrevious() !== null) {
            $form['cause'] = $restored->getPrevious()->getMessage();
        }

        return $form;
    }

    /**
     * A value as plain data: objects as their public properties, enums as their values, recursively.
     */
    private static function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            \is_object($value) => \array_map(self::plain(...), \get_object_vars($value)),
            \is_array($value) => \array_map(self::plain(...), $value),
            default => $value,
        };
    }
}
