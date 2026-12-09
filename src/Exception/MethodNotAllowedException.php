<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\Error\ErrorContext;

/**
 * The endpoint doesn't accept the HTTP method (`method_not_allowed`).
 */
final class MethodNotAllowedException extends ApiException
{
    /**
     * @internal
     */
    public function __construct(
        string $message,
        ErrorContext $context,
        /** The response's `Allow` header. */
        public readonly ?string $allow,
    ) {
        parent::__construct($message, 405, 'method_not_allowed', false, $context);
    }
}
