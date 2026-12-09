<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Http\Response;

/**
 * The result of one attempt.
 *
 * @internal
 */
final readonly class Sent
{
    public function __construct(
        /** The response, or null when no complete response arrived; a partial one when the body broke. */
        public ?Response $response,
        public bool $timedOut,
        public ?\Throwable $error,
        public float $sentAt,
    ) {}
}
