<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * A binding that names a step value that step didn't produce, which fails the run.
 */
final class BindingFailure extends \RuntimeException
{
    public function __construct(string $ref)
    {
        parent::__construct("a binding to a value no step produced: {$ref}");
    }
}
