<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Exception\ApiException;
use AlsoAsked\Api\Model\FieldError;

/**
 * What an error response is: the exception class it maps to, whether sending it again is safe and what its body added.
 *
 * @internal
 */
final readonly class Classification
{
    /**
     * @param class-string<ApiException> $class the exception class the response maps to
     * @param bool $retryable whether sending the request again may help
     * @param null|string $allow the `Allow` header of a 405, or null
     * @param list<FieldError> $fieldErrors the field errors of a validation error
     * @param null|string $message the body's `message`, or null when it has none
     */
    public function __construct(
        public string $class,
        public bool $retryable,
        public ?string $allow,
        public array $fieldErrors,
        public ?string $message,
    ) {}
}
