<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\Error\ErrorContext;
use AlsoAsked\Api\Model\FieldError;

/**
 * The API rejected the request's values (`validation`); fieldErrors says which.
 */
final class ValidationException extends ApiException
{
    /**
     * @internal
     *
     * @param list<FieldError> $fieldErrors
     */
    public function __construct(
        string $message,
        ErrorContext $context,
        /** The problems the API found, by wire field name; empty when the body listed none. */
        public readonly array $fieldErrors,
        int $statusCode = 422,
    ) {
        parent::__construct($message, $statusCode, 'validation', false, $context);
    }
}
