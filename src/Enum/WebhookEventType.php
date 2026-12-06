<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

/**
 * The type of a webhook event, for comparing with a WebhookEvent's type.
 */
enum WebhookEventType: string
{
    /** A search was created. */
    case SearchCreated = 'search_created';

    /** A search started running. */
    case SearchStarted = 'search_started';

    /** A search is complete with the status success. */
    case SearchSucceeded = 'search_succeeded';

    /** A search failed. */
    case SearchFailed = 'search_failed';
}
