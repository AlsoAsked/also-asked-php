<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

use AlsoAsked\Api\Internal\Stub;

/**
 * A term's status from a response, kept as sent, so a value this SDK version doesn't know still reads.
 *
 * Compare with `is(QueryStatus::...)` or `->case`, never with `===` against a QueryStatus case. A match on `->case` needs a
 * default arm, because the API can add values.
 */
final readonly class QueryStatusValue
{
    /** The QueryStatus case for the status, or null for a value this SDK version doesn't know. */
    public ?QueryStatus $case;

    /**
     * @internal
     */
    public function __construct(
        /** The status exactly as the API sent it. */
        public string $value,
    ) {
        $this->case = QueryStatus::tryFrom($value);
    }

    /**
     * Whether the status equals the given case's value.
     */
    public function is(QueryStatus $case): bool
    {
        Stub::notImplemented();
    }
}
