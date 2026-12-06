<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

use AlsoAsked\Api\Internal\Stub;

/**
 * A language code from a response, kept as sent, so a value this SDK version doesn't know still reads.
 *
 * Compare with `is(Language::...)` or `->case`, never with `===` against a Language case. A match on `->case` needs a
 * default arm, because the API can add values.
 */
final readonly class LanguageValue
{
    /** The Language case for the code, or null for a value this SDK version doesn't know. */
    public ?Language $case;

    /**
     * @internal
     */
    public function __construct(
        /** The code exactly as the API sent it. */
        public string $value,
    ) {
        $this->case = Language::tryFrom($value);
    }

    /**
     * Whether the code equals the given case's value.
     */
    public function is(Language $case): bool
    {
        Stub::notImplemented();
    }
}
