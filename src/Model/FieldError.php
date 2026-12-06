<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

/**
 * One problem the API found in a request, from a ValidationException.
 */
final readonly class FieldError
{
    /**
     * @internal
     */
    public function __construct(
        /** The request field with the problem, by its wire name (for example `notify_webhooks`), or null. */
        public ?string $field,
        /** What is wrong with the field. */
        public string $message,
    ) {}
}
