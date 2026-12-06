<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

use AlsoAsked\Api\Internal\Stub;

/**
 * A region code from a response, kept as sent, so a value this SDK version doesn't know still reads.
 *
 * Compare with `is(Region::...)` or `->case`, never with `===` against a Region case. A match on `->case` needs a
 * default arm, because the API can add values.
 */
final readonly class RegionValue
{
    /** The Region case for the code, or null for a value this SDK version doesn't know. */
    public ?Region $case;

    /**
     * @internal
     */
    public function __construct(
        /** The code exactly as the API sent it. */
        public string $value,
    ) {
        $this->case = Region::tryFrom($value);
    }

    /**
     * Whether the code equals the given case's value.
     */
    public function is(Region $case): bool
    {
        Stub::notImplemented();
    }
}
