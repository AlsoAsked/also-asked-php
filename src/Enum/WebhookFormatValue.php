<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

use AlsoAsked\Api\Internal\Stub;

/**
 * The body format of a webhook event, kept as sent, so a value this SDK version doesn't know still reads.
 *
 * Compare with `is(WebhookFormat::...)` or `->case`, never with `===` against a WebhookFormat case. A match on `->case` needs a
 * default arm, because the API can add values.
 */
final readonly class WebhookFormatValue
{
    /** The WebhookFormat case for the format, or null for a value this SDK version doesn't know. */
    public ?WebhookFormat $case;

    /**
     * @internal
     */
    public function __construct(
        /** The format exactly as the API sent it. */
        public string $value,
    ) {
        $this->case = WebhookFormat::tryFrom($value);
    }

    /**
     * Whether the format equals the given case's value.
     */
    public function is(WebhookFormat $case): bool
    {
        Stub::notImplemented();
    }
}
