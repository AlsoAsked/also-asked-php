<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

/**
 * The 1-based numbers the next retry, conflict wait and 429 wait of a call would have.
 *
 * @internal
 */
final readonly class Tries
{
    public function __construct(public int $retry, public int $conflict, public int $rateLimit) {}
}
