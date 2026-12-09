<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

/**
 * The body of a response broke while it was read; the response keeps the headers that arrived.
 *
 * @internal
 */
final class BodyReadFailure extends \RuntimeException
{
    /**
     * A failed body read that keeps the response so far.
     *
     * @param Response $response the response with the headers that arrived and no body
     * @param bool $timedOut whether the failure was a timeout
     * @param null|\Throwable $cause the failure of the transfer
     */
    public function __construct(
        public readonly Response $response,
        public readonly bool $timedOut,
        ?\Throwable $cause,
    ) {
        parent::__construct($cause?->getMessage() ?? 'The body read failed', 0, $cause);
    }
}
