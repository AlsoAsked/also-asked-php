<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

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
     * @param class-string<ApiException> $class
     * @param list<FieldError>           $fieldErrors
     */
    public function __construct(
        public string $class,
        public bool $retryable,
        public ?string $allow,
        public array $fieldErrors,
        public ?string $message,
    ) {}
}
