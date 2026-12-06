<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

use AlsoAsked\Api\Internal\Stub;

/**
 * An environment from a signed webhook body, kept as sent, so a value this SDK version doesn't know still reads.
 *
 * Compare with `is(Environment::...)` or `->case`, never with `===` against a Environment case. A match on `->case` needs a
 * default arm, because the API can add values.
 */
final readonly class EnvironmentValue
{
    /** The Environment case for the environment, or null for a value this SDK version doesn't know. */
    public ?Environment $case;

    /**
     * @internal
     */
    public function __construct(
        /** The environment exactly as the API sent it. */
        public string $value,
    ) {
        $this->case = Environment::tryFrom($value);
    }

    /**
     * Whether the environment equals the given case's value.
     */
    public function is(Environment $case): bool
    {
        Stub::notImplemented();
    }
}
