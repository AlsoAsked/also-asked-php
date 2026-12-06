<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

use AlsoAsked\Api\Internal\Stub;

/**
 * A search status from a response, kept as sent, so a value this SDK version doesn't know still reads.
 *
 * Compare with `is(SearchStatus::...)` or `->case`, never with `===` against a SearchStatus case. A match on `->case` needs a
 * default arm, because the API can add values.
 */
final readonly class SearchStatusValue
{
    /** The SearchStatus case for the status, or null for a value this SDK version doesn't know. */
    public ?SearchStatus $case;

    /**
     * @internal
     */
    public function __construct(
        /** The status exactly as the API sent it. */
        public string $value,
    ) {
        $this->case = SearchStatus::tryFrom($value);
    }

    /**
     * Whether the status equals the given case's value.
     */
    public function is(SearchStatus $case): bool
    {
        Stub::notImplemented();
    }
}
