<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http\Transport;

use AlsoAsked\Api\Internal\Http\BodyFailure;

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
    /**
     * A cause with its message and code.
     */
    private function __construct(string $message, int $code)
    {
        parent::__construct($message, $code);
    }

    /**
     * The cause of a connection error as the SDK keeps it, made from a failure of the HTTP client.
     */
    public static function of(
        #[\SensitiveParameter]
        \Throwable $original,
        #[\SensitiveParameter]
        string $apiKey = '',
    ): self {
        while ($original instanceof BodyFailure && $original->getPrevious() !== null) {
            $original = $original->getPrevious();
        }

        return self::fromDescription($original::class, $original->getMessage(), (int) $original->getCode(), $apiKey);
    }

    /**
     * A cause from the class, message and code of a failure whose exception cannot be kept.
     */
    public static function fromDescription(
        string $class,
        string $message,
        int $code,
        #[\SensitiveParameter]
        string $apiKey = '',
    ): self {
        return new self($class.': '.($apiKey === '' ? $message : \str_replace($apiKey, '[redacted]', $message)), $code);
    }
}
