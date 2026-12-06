<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

use AlsoAsked\Api\Enum\EnvironmentValue;
use AlsoAsked\Api\Enum\WebhookEventTypeValue;
use AlsoAsked\Api\Enum\WebhookFormatValue;

/**
 * A verified webhook event, as Webhooks::verify() returns it.
 *
 * Branch on `$event->search->status`, never on the event type alone. Deduplicate on eventId: a retry sends the same
 * event ID with a new timestamp and signature.
 */
final readonly class WebhookEvent
{
    /**
     * @internal
     */
    public function __construct(
        /** The event ID, the same on every retry of one event; null for a v1 body. */
        public ?string $eventId,
        /** The body format: v1.1, or v1 for searches made through API v1. */
        public WebhookFormatValue $format,
        /** The event type from the signed body; null for a v1 body. */
        public ?WebhookEventTypeValue $type,
        /** The environment the search ran in, from the signed body; null for a v1 body. */
        public ?EnvironmentValue $environment,
        /** The search the event is about, in its state when the body was built. */
        public Search $search,
    ) {}
}
