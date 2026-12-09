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
    /**
     * @param null|Response $response the response, or null when no complete response arrived; a partial one when the
     *                                body broke
     * @param bool $timedOut whether the failure was a timeout
     * @param null|\Throwable $error the failure that cut the attempt short, or null when it completed
     * @param float $sentAt the clock's Unix seconds when the attempt was sent
     */
    public function __construct(
        public ?Response $response,
        public bool $timedOut,
        public ?\Throwable $error,
        public float $sentAt,
    ) {}
}
