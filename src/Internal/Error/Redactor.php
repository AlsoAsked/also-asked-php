<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Model\FieldError;
use AlsoAsked\Api\Model\ResponseMeta;

/**
 * Removes the client's API key from text that came from outside the SDK before it becomes error text.
 *
 * @internal
 */
final readonly class Redactor
{
    private \SensitiveParameterValue $key;

    /**
     * A redactor for one API key.
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
    ) {
        $this->key = new \SensitiveParameterValue($apiKey);
    }

    /**
     * The text with every occurrence of the API key replaced.
     */
    public function text(string $text): string
    {
        $apiKey = $this->apiKey();

        return $apiKey === '' ? $text : \str_replace($apiKey, '[redacted]', $text);
    }

    /**
     * The text with the API key replaced, or null when it is null.
     */
    public function nullable(?string $text): ?string
    {
        return $text === null ? null : $this->text($text);
    }

    /**
     * Metadata with its server-supplied request and Ray IDs redacted.
     */
    public function meta(?ResponseMeta $meta): ?ResponseMeta
    {
        if ($meta === null) {
            return null;
        }

        return new ResponseMeta(
            $this->nullable($meta->requestId),
            $this->nullable($meta->rayId),
            $meta->credits,
            $meta->rateLimit,
            $meta->idempotencyKey,
            $meta->replayed,
        );
    }

    /**
     * A request identity with its server-supplied request and Ray IDs redacted.
     */
    public function identity(RequestIdentity $identity): RequestIdentity
    {
        return new RequestIdentity(
            \array_map($this->text(...), $identity->requestIds),
            \array_map($this->text(...), $identity->rayIds),
            $identity->endpoint,
            $identity->lastResponseAt,
            $identity->lastAttemptAt,
        );
    }

    /**
     * Call facts with their server-supplied IDs redacted.
     */
    public function facts(CallFacts $facts): CallFacts
    {
        return new CallFacts(
            $this->identity($facts->identity),
            $facts->attempts,
            $facts->idempotencyKey,
            $facts->searchId,
            $facts->resumePage,
            $facts->unknownOutcome,
            $this->meta($facts->lastMeta),
            $facts->lastRetryAfter,
            $facts->searchKnown,
            $facts->lastResponseConflict,
        );
    }

    /**
     * Wait facts with their server-supplied IDs redacted.
     */
    public function waitFacts(WaitFacts $facts): WaitFacts
    {
        return new WaitFacts(
            $facts->key,
            $facts->lastSearch,
            $facts->identity === null ? null : $this->identity($facts->identity),
            $this->meta($facts->meta),
            $facts->retryAfter,
            $facts->attempts,
        );
    }

    /**
     * A classification with its server-supplied allow header, field errors and message redacted.
     */
    public function classification(Classification $classified): Classification
    {
        $fieldErrors = [];
        foreach ($classified->fieldErrors as $error) {
            $fieldErrors[] = new FieldError(
                $this->nullable($error->field),
                $this->text($error->message),
            );
        }

        return new Classification(
            $classified->class,
            $classified->retryable,
            $this->nullable($classified->allow),
            $fieldErrors,
            $this->nullable($classified->message),
        );
    }

    /**
     * A cause whose message holds the API key, as a copy with the message redacted.
     */
    public function cause(?\Throwable $cause): ?\Throwable
    {
        if ($cause === null) {
            return null;
        }
        $message = $this->text($cause->getMessage());
        if ($message === $cause->getMessage()) {
            return $cause;
        }
        if ($cause instanceof DecodeFailure) {
            return new DecodeFailure($message, $cause->getPrevious());
        }

        return $cause;
    }

    /**
     * The API key held by this redactor.
     */
    private function apiKey(): string
    {
        $key = $this->key->getValue();

        return \is_string($key) ? $key : '';
    }
}
