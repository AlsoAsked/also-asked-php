<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

use AlsoAsked\Api\Internal\Stub;

/**
 * A webhook event type from a signed body, kept as sent, so a value this SDK version doesn't know still reads.
 *
 * Compare with `is(WebhookEventType::...)` or `->case`, never with `===` against a WebhookEventType case. A match on `->case` needs a
 * default arm, because the API can add values.
 */
final readonly class WebhookEventTypeValue
{
    /** The WebhookEventType case for the event type, or null for a value this SDK version doesn't know. */
    public ?WebhookEventType $case;

    /**
     * @internal
     */
    public function __construct(
        /** The event type exactly as the API sent it. */
        public string $value,
    ) {
        $this->case = WebhookEventType::tryFrom($value);
    }

    /**
     * Whether the event type equals the given case's value.
     */
    public function is(WebhookEventType $case): bool
    {
        Stub::notImplemented();
    }
}
