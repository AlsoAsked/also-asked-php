<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\Model\ResponseMeta;

/**
 * Resolves a scenario `$ref` binding against the outcomes of the steps that have run.
 */
final class Bindings
{
    private function __construct() {}

    /**
     * The value a binding names, and whether the step produced it.
     *
     * @param array<string, mixed> $steps
     *
     * @return array{found: bool, value: mixed}
     */
    public static function resolve(string $ref, array $steps): array
    {
        $parts = \explode('.', $ref);
        if (\count($parts) < 2) {
            return ['found' => false, 'value' => null];
        }
        $stepId = \array_shift($parts);
        if (!\array_key_exists($stepId, $steps)) {
            return ['found' => false, 'value' => null];
        }
        $outcome = $steps[$stepId];
        $kind = \array_shift($parts);
        $sdkError = $outcome instanceof \Throwable && !$outcome instanceof Cancelled && !$outcome instanceof BindingFailure;
        $value = match ($kind) {
            'value' => $outcome instanceof \Throwable ? null : Normaliser::value($outcome),
            'error' => $sdkError ? Normaliser::error($outcome) : null,
            'meta' => self::meta($outcome),
            default => null,
        };
        if ($value === null) {
            return ['found' => false, 'value' => null];
        }
        foreach ($parts as $part) {
            if (\is_array($value)) {
                if (!\array_key_exists($part, $value)) {
                    return ['found' => false, 'value' => null];
                }
                $value = $value[$part];
            } elseif (\is_object($value)) {
                $fields = \get_object_vars($value);
                if (!\array_key_exists($part, $fields)) {
                    return ['found' => false, 'value' => null];
                }
                $value = $fields[$part];
            } else {
                return ['found' => false, 'value' => null];
            }
            if ($value === null) {
                return ['found' => false, 'value' => null];
            }
        }

        return ['found' => true, 'value' => $value];
    }

    private static function meta(mixed $outcome): mixed
    {
        $meta = match (true) {
            $outcome instanceof ResponseMeta => $outcome,
            \is_object($outcome) && \property_exists($outcome, 'meta') => $outcome->meta,
            default => null,
        };

        return $meta instanceof ResponseMeta ? Normaliser::value($meta) : null;
    }
}
