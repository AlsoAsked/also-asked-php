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
    /**
     * A decode failure with its reason and, when the JSON parser gave one, its cause.
     *
     * @param bool $v1Webhook whether the failure is a webhook body created through API v1
     */
    public function __construct(
        string $message,
        ?\Throwable $previous = null,
        public readonly bool $v1Webhook = false,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
