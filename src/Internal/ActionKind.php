<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * The three things a response can ask for.
 *
 * @internal
 */
enum ActionKind
{
    case Done;
    case Raise;
    case Retry;
}
