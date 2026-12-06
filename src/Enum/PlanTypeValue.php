<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

use AlsoAsked\Api\Internal\Stub;

/**
 * A plan type from a response, kept as sent, so a value this SDK version doesn't know still reads.
 *
 * Compare with `is(PlanType::...)` or `->case`, never with `===` against a PlanType case. A match on `->case` needs a
 * default arm, because the API can add values.
 */
final readonly class PlanTypeValue
{
    /** The PlanType case for the plan type, or null for a value this SDK version doesn't know. */
    public ?PlanType $case;

    /**
     * @internal
     */
    public function __construct(
        /** The plan type exactly as the API sent it. */
        public string $value,
    ) {
        $this->case = PlanType::tryFrom($value);
    }

    /**
     * Whether the plan type equals the given case's value.
     */
    public function is(PlanType $case): bool
    {
        Stub::notImplemented();
    }
}
