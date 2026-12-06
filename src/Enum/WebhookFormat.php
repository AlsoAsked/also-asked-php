<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

/**
 * The body format of a webhook event: v1.1, or v1 for searches made through API v1.
 */
enum WebhookFormat: string
{
    /** A v1 body, parsed best-effort: no event ID, type or environment. */
    case V1 = 'v1';

    /** A v1.1 body, with an event ID, type and environment. */
    case V11 = 'v1.1';
}
