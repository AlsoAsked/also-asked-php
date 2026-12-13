<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

use AlsoAsked\Api\Enum\EnvironmentValue;
use AlsoAsked\Api\Enum\WebhookEventTypeValue;
use AlsoAsked\Api\Enum\WebhookFormatValue;
use AlsoAsked\Api\Model\WebhookEvent;

/**
 * Parses the body of an authentic webhook into a WebhookEvent, as version 1 or version 1.1 of the format.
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
     * @throws DecodeFailure when the body isn't a JSON object or its search has no ID
     */
    public static function hydrate(string $raw): WebhookEvent
    {
        $body = Json::object(Json::parse($raw), 'body is not a JSON object');
        $isV1 = !\array_key_exists('event_id', $body);
        if ($isV1) {
            $body = WebhookV1Normaliser::normalise($body);
        }
        $search = SearchHydrator::hydrate($body);
        $eventId = $body['event_id'] ?? null;
        if (!$isV1 && !\is_string($eventId)) {
            throw new DecodeFailure('event_id is not a string');
        }
        $type = $body['event_type'] ?? null;
        $environment = $body['environment'] ?? null;

        return new WebhookEvent(
            $isV1 ? null : $eventId,
            new WebhookFormatValue($isV1 ? 'v1' : 'v1.1'),
            !$isV1 && \is_string($type) ? new WebhookEventTypeValue($type) : null,
            !$isV1 && \is_string($environment) ? new EnvironmentValue($environment) : null,
            $search,
        );
    }
}
