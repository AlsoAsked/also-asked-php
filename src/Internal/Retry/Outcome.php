<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

/**
 * What handling one response leaves for the attempt loop, when it didn't finish the call.
 *
 * @internal
 */
enum Outcome
{
    /** The response asked for another attempt, and the wait before it has passed. */
    case Retry;

    /** The response came in but its body broke, so the attempt counts as a failed connection. */
    case Interrupted;
}
