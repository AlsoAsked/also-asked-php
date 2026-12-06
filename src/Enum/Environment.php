<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

/**
 * The API environment: live or sandbox, as a key prefix, a client's assertion or a webhook event says.
 */
enum Environment: string
{
    /** The live API at alsoaskedapi.com; searches cost credits. */
    case Live = 'live';

    /** The sandbox API at sandbox.alsoaskedapi.com; searches cost sandbox credits. */
    case Sandbox = 'sandbox';
}
