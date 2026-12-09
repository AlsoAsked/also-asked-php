<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

use AlsoAsked\Api\Model\FieldError;

/**
 * Builds the FieldError list of a validation error from the `errors` of its body.
 *
 * @internal
 */
final class FieldErrorHydrator
{
    private function __construct() {}

    /**
     * The field errors of a validation error's `errors`.
     *
     * @return list<FieldError>
     */
    public static function hydrate(mixed $wire): array
    {
        $errors = [];
        foreach (Coerce::listOf($wire) as $item) {
            $data = \is_array($item) ? $item : [];
            $field = $data['field'] ?? null;
            $errors[] = new FieldError(\is_string($field) ? $field : null, Coerce::text($data['message'] ?? null));
        }

        return $errors;
    }
}
