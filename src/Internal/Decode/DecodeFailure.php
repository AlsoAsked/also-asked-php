<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Decode;

/**
 * A body that doesn't decode into a model.
 *
 * @internal
 */
final class DecodeFailure extends \RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
