<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

use AlsoAsked\Api\Enum\EnvironmentValue;
use AlsoAsked\Api\Enum\WebhookEventTypeValue;
use AlsoAsked\Api\Enum\WebhookFormatValue;
use AlsoAsked\Api\Model\WebhookEvent;

/**
 * Parses the body of a verified version 1.1 webhook into a WebhookEvent.
 *
 * It verifies nothing: the caller has checked the signature.
 *
 * @internal
 */
final class WebhookEventHydrator
{
    private function __construct() {}

    /**
     * The event of a raw webhook body.
     *
     * @throws DecodeFailure when the body isn't a JSON object, was created through API v1, or its search has no ID
     */
    public static function hydrate(string $raw): WebhookEvent
    {
        $body = Json::object(Json::parse($raw), 'body is not a JSON object');
        if (!\array_key_exists('event_id', $body)) {
            throw new DecodeFailure(
                'The webhook body was created through API v1, which this SDK does not decode.',
                v1Webhook: true,
            );
        }
        $eventId = $body['event_id'];
        if (!\is_string($eventId)) {
            throw new DecodeFailure('event_id is not a string');
        }
        $search = SearchHydrator::hydrate($body);
        $type = $body['event_type'] ?? null;
        $environment = $body['environment'] ?? null;

        return new WebhookEvent(
            $eventId,
            new WebhookFormatValue('v1.1'),
            \is_string($type) ? new WebhookEventTypeValue($type) : null,
            \is_string($environment) ? new EnvironmentValue($environment) : null,
            $search,
        );
    }
}
