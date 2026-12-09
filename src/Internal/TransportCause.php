<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * The cause of a connection error as the SDK keeps it: the failure's message and class name, and nothing else.
 *
 * An HTTP client's own exception holds its request, with the `X-Api-Key` header, in properties and in its trace's
 * arguments, which `print_r`, `var_dump` and `var_export` print. This copy has no request and no previous exception.
 *
 * @internal
 */
final class TransportCause extends \RuntimeException
{
    private function __construct(string $message, int $code, public readonly string $causeClass)
    {
        parent::__construct($message, $code);
    }

    public static function of(
        #[\SensitiveParameter]
        \Throwable $original,
    ): self {
        return new self($original::class.': '.$original->getMessage(), (int) $original->getCode(), $original::class);
    }
}
