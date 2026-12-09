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
    public function __construct(
        public readonly Response $response,
        public readonly bool $timedOut,
        ?\Throwable $cause,
    ) {
        parent::__construct($cause?->getMessage() ?? 'The body read failed', 0, $cause);
    }
}
