<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

use AlsoAsked\Api\Internal\Error\ErrorContext;
use AlsoAsked\Api\Model\RateLimit;

/**
 * The base of every exception the SDK throws.
 *
 * The fields hold what the last response of the failing request said, also when its last attempt got none; each is
 * null when that response didn't carry it, or when no attempt of the request got a response. Server-supplied response
 * text and headers are returned as received; the SDK's own wording and the serialised form never include the API key
 * or the webhook signing key.
 *
 * serialize() keeps the message, code, file, line and every error field (scalars, lists and SDK value objects), and
 * drops only getPrevious() and the trace, which can hold the request with its `X-Api-Key`; unserialize() restores
 * them, with no previous exception and an empty trace.
 */
abstract class AlsoAskedException extends \Exception
{
    /** Whether sending this exact call again is safe; always false for an error performSearch() raises once the search exists. */
    public readonly bool $retryable;

    /** The request ID to give support: the last `X-Request-Id` the call saw, or null when no response had one. */
    public readonly ?string $requestId;

    /** The last `CF-Ray` header, or the Ray ID of a Cloudflare error body. */
    public readonly ?string $rayId;

    /** The account's spendable credits from the last response's `X-AlsoAsked-Credits`. */
    public readonly ?int $credits;

    /** The rate limit from the last response's `X-RateLimit-*` headers. */
    public readonly ?RateLimit $rateLimit;

    /** The last response's `Retry-After`, in seconds from when it arrived. */
    public readonly float|int|null $retryAfter;

    /** The ID of the search the call was waiting on, when it was known. */
    public readonly ?string $searchId;

    /**
     * @internal
     */
    public function __construct(
        string $message,
        bool $retryable,
        ErrorContext $context = new ErrorContext(),
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
        $this->retryable = $retryable && !$context->searchKnown;
        $this->requestId = $context->requestId;
        $this->rayId = $context->rayId;
        $this->credits = $context->credits;
        $this->rateLimit = $context->rateLimit;
        $this->retryAfter = $context->retryAfter;
        $this->searchId = $context->searchId;
    }

    /**
     * Keep the message, code, file, line and every error field, and drop getPrevious() and the trace.
     *
     * @return array<string, mixed>
     */
    final public function __serialize(): array
    {
        $data = [
            'message' => $this->message,
            'code' => $this->code,
            'file' => $this->file,
            'line' => $this->line,
        ];
        foreach (self::errorFields() as $field) {
            $data[$field->getName()] = $field->getValue($this);
        }

        return $data;
    }

    /**
     * Restore what __serialize() kept, with no previous exception and an empty trace.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws \UnexpectedValueException when $data lacks a field or the message, code, file or line has the wrong type
     */
    final public function __unserialize(array $data): void
    {
        $message = $data['message'] ?? null;
        $code = $data['code'] ?? null;
        $file = $data['file'] ?? null;
        $line = $data['line'] ?? null;
        if (!\is_string($message) || !\is_int($code) || !\is_string($file) || !\is_int($line)) {
            throw new \UnexpectedValueException(
                'The serialised '.static::class.' has no valid message, code, file or line',
            );
        }
        $this->message = $message;
        $this->code = $code;
        $this->file = $file;
        $this->line = $line;
        (new \ReflectionProperty(\Exception::class, 'trace'))->setValue($this, []);
        foreach (self::errorFields() as $field) {
            $name = $field->getName();
            if (!\array_key_exists($name, $data)) {
                throw new \UnexpectedValueException('The serialised '.static::class." has no {$name}");
            }
            // A value of the wrong type throws a TypeError.
            $field->setValue($this, $data[$name]);
        }
    }

    /**
     * The properties the SDK's exception classes declare, without those of \Exception.
     *
     * Each comes from the class that declares it, because PHP 8.3 lets reflection initialise a readonly property only
     * through that class.
     *
     * @return list<\ReflectionProperty>
     */
    private static function errorFields(): array
    {
        $fields = [];
        for ($class = new \ReflectionClass(static::class); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if (!$property->isStatic() && $property->getDeclaringClass()->getName() === $class->getName()) {
                    $fields[] = $property;
                }
            }
            if ($class->getName() === self::class) {
                break;
            }
        }

        return $fields;
    }
}
