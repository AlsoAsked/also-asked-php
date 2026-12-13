<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Exception\ApiException;
use AlsoAsked\Api\Exception\AuthenticationException;
use AlsoAsked\Api\Exception\BadRequestException;
use AlsoAsked\Api\Exception\IdempotencyKeyMismatchException;
use AlsoAsked\Api\Exception\InsufficientCreditsException;
use AlsoAsked\Api\Exception\InsufficientPlanException;
use AlsoAsked\Api\Exception\MethodNotAllowedException;
use AlsoAsked\Api\Exception\NotFoundException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Exception\ServerException;
use AlsoAsked\Api\Exception\UnknownEndpointException;
use AlsoAsked\Api\Exception\ValidationException;
use AlsoAsked\Api\Internal\Decode\FieldErrorHydrator;
use AlsoAsked\Api\Internal\Http\ErrorBody;
use AlsoAsked\Api\Internal\Http\Status;

/**
 * Decides what an error response is.
 *
 * It names the exception class of the body's type (any 429 is a rate limit, whatever its type), whether sending the
 * request again may help, and what the body adds.
 * It reads the response and nothing else.
 *
 * @internal
 */
final class ErrorClassifier
{
    /** The exception class of each error type of the contract's "Error types" table. */
    private const CLASSES = [
        'missing_api_key' => AuthenticationException::class,
        'api_access_disabled' => AuthenticationException::class,
        'invalid_api_key' => AuthenticationException::class,
        'insufficient_plan' => InsufficientPlanException::class,
        'insufficient_credits' => InsufficientCreditsException::class,
        'invalid_body' => BadRequestException::class,
        'not_found' => NotFoundException::class,
        'unknown_endpoint' => UnknownEndpointException::class,
        'method_not_allowed' => MethodNotAllowedException::class,
        'validation' => ValidationException::class,
        'idempotency_key_mismatch' => IdempotencyKeyMismatchException::class,
        'rate_limit_exceeded' => RateLimitException::class,
        'internal_server' => ServerException::class,
    ];

    /** The types whose requests may succeed on a retry whatever the status. */
    private const RETRYABLE_TYPES = ['rate_limit_exceeded', 'internal_server'];

    /** The typed responses that prove no search exists under the key: the status, then the types of that status. */
    private const PROVES_NO_SEARCH = [
        400 => ['invalid_body'],
        402 => ['insufficient_credits'],
        422 => ['validation', 'idempotency_key_mismatch'],
    ];

    private function __construct() {}

    /**
     * What an error response is, from its status and body.
     *
     * @param null|string $allow the response's `Allow` header, which a 405 error carries
     */
    public static function classify(int $status, ErrorBody $body, ?string $allow): Classification
    {
        $type = $body->type();
        if ($type === null) {
            return self::untyped($status);
        }
        $class = $status === 429 ? RateLimitException::class : (self::CLASSES[$type] ?? ApiException::class);

        return new Classification(
            $class,
            self::retryable($status, $type, $class),
            $type === 'method_not_allowed' ? $allow : null,
            $type === 'validation' ? FieldErrorHydrator::hydrate($body->value('errors')) : [],
            $body->string('message'),
        );
    }

    /**
     * Whether a typed error response proves that no search exists under the call's key.
     *
     * The call's outcome is then known: it is a refusal of the request itself.
     */
    public static function provesNoSearch(int $status, ?string $type): bool
    {
        return \in_array($type, self::PROVES_NO_SEARCH[$status] ?? [], true);
    }

    /**
     * The classification of a response whose body names no type.
     *
     * A 429 is a rate limit, any other is a plain ApiException.
     */
    private static function untyped(int $status): Classification
    {
        $rateLimited = $status === 429;

        return new Classification(
            $rateLimited ? RateLimitException::class : ApiException::class,
            $rateLimited || Status::isTransientServerError($status),
            null,
            [],
            null,
        );
    }

    /**
     * Whether a typed error may pass on a retry.
     *
     * Any 429 may, whatever its type, and so may a transient 5xx and a type that always does, unless its class is a
     * definite refusal.
     *
     * @param class-string<ApiException> $class
     */
    private static function retryable(int $status, string $type, string $class): bool
    {
        if ($status === 429 || \in_array($type, self::RETRYABLE_TYPES, true)) {
            return true;
        }

        return $class === ApiException::class && Status::isTransientServerError($status);
    }
}
