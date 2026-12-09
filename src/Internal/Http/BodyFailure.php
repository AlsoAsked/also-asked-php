<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

/**
 * A transfer that broke while the body was read: a timeout, a reset or a cut-off body.
 *
 * @internal
 */
final class BodyFailure extends \RuntimeException
{
    /**
     * A transfer failure with its reason.
     *
     * @param bool $timedOut whether the failure was a timeout
     */
    public function __construct(string $message, public readonly bool $timedOut = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
