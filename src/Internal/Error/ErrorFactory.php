<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ApiConnectionException;
use AlsoAsked\Api\Exception\ApiException;
use AlsoAsked\Api\Exception\ApiTimeoutException;
use AlsoAsked\Api\Exception\MethodNotAllowedException;
use AlsoAsked\Api\Exception\NotFoundException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Exception\SearchDeletedException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Exception\SearchWaitTimeoutException;
use AlsoAsked\Api\Exception\UnexpectedResponseException;
use AlsoAsked\Api\Exception\ValidationException;
use AlsoAsked\Api\Internal\Http\MetaCopy;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Internal\Http\Status;
use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Model\ResponseMeta;

/**
 * Builds the SDK's errors from responses and failed attempts.
 *
 * It classifies nothing and words nothing: ErrorClassifier decides what a response is, Messages words it, and this
 * class puts the two with the call's IDs into the exception.
 *
 * @internal
 */
final class ErrorFactory
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * What an error response tells about its call, to keep for the wait timeout that may follow.
     *
     * That is its metadata, with the Ray ID of the body when no header had one, and the request identity that goes with
     * it.
     */
    public function observe(Response $response, CallFacts $facts): Observation
    {
        $meta = $response->meta($facts->idempotencyKey);
        $identity = $facts->identity;
        $rayId = $response->errorBody()->string('ray_id');
        if ($meta->rayId === null && $rayId !== null) {
            $meta = MetaCopy::withRayId($meta, $rayId);
            $identity = $identity->rayIds === [] ? $identity->withRayIds([$rayId]) : $identity;
        }

        return new Observation($meta, $identity);
    }

    /**
     * The error for a response that isn't a success; the caller throws it.
     *
     * After an ambiguous POST /search it is the unknown outcome, with the response's own error as its cause, unless
     * the response proves that no search was created.
     */
    public function forResponse(Response $response, CallFacts $facts, Observation $seen): AlsoAskedException
    {
        $error = $this->responseOnly($response, $facts, $seen);
        $unknown = $facts->unknownOutcome;
        $retryAfter = $response->retryAfter($this->clock->now());
        if ($unknown === null) {
            return $error;
        }
        if (Status::isRedirect($response->status)) {
            $meta = $response->meta($facts->idempotencyKey);

            return $this->outcomeUnknown($facts, $unknown, $meta, $retryAfter, $error);
        }
        if (ErrorClassifier::provesNoSearch($response->status, $response->errorBody()->type())) {
            return $error;
        }

        return $this->outcomeUnknown($facts->withIdentity($seen->identity), $unknown, $seen->meta, $retryAfter, $error);
    }

    /**
     * The error a response that isn't a success makes on its own, the cause of an unknown outcome.
     */
    public function responseOnly(Response $response, CallFacts $facts, Observation $seen): AlsoAskedException
    {
        if (Status::isRedirect($response->status)) {
            return $this->redirect($response, $facts);
        }
        $retryAfter = $response->retryAfter($this->clock->now());
        $classified = ErrorClassifier::classify($response->status, $response->errorBody(), $response->header('Allow'));
        $facts = $facts->withIdentity($seen->identity);
        $identity = $seen->identity;
        $message = Messages::forResponse($classified->class, $classified->message, $response, $retryAfter, $identity);
        // A typed not_found means the search is gone, so waiting for it would only 404 again.
        if ($classified->class !== NotFoundException::class) {
            $message = $this->known($facts, $identity, $message);
        }

        return $this->make(
            $classified,
            $message,
            $response,
            $facts->context($seen->meta, $retryAfter),
            $facts->resumePage,
        );
    }

    /**
     * A 2xx body that doesn't decode.
     *
     * @param null|string $resendKey the key of a search that may exist, which the message asks the caller to resend
     *                               with
     */
    public function decodeFailure(
        Response $response,
        CallFacts $facts,
        ResponseMeta $meta,
        ?string $resendKey,
        \Throwable $cause,
    ): UnexpectedResponseException {
        $identity = $facts->identity;

        return new UnexpectedResponseException(
            $this->known(
                $facts,
                $identity,
                Messages::decodeFailure($response->status, $identity, $resendKey, $response->unsupportedEncoding),
            ),
            $response->status,
            $facts->context($meta, null),
            $response->contentType(),
            Messages::excerpt($response->body),
            null,
            $cause,
        );
    }

    /**
     * A search that may have been created and charged: the error that carries the key to resend with.
     */
    public function outcomeUnknown(
        CallFacts $facts,
        UnknownOutcome $unknown,
        ?ResponseMeta $meta,
        ?float $retryAfter,
        ?\Throwable $cause,
    ): SearchOutcomeUnknownException {
        return new SearchOutcomeUnknownException(
            Messages::outcomeUnknown($unknown, $facts->attempts, $facts->identity),
            $unknown->key,
            $unknown->inputs,
            $unknown->firstSentAt,
            $facts->context($meta, $retryAfter),
            $cause,
        );
    }

    /**
     * A search that was still running when the wait ran out.
     */
    public function waitTimeout(string $searchId, WaitFacts $facts): SearchWaitTimeoutException
    {
        return new SearchWaitTimeoutException(
            Messages::waitTimeout($searchId, $facts->identity),
            $facts->context($searchId),
            $facts->lastSearch,
            $facts->key,
        );
    }

    /**
     * A search that the API reports as deleted in the response to its own `POST /search`.
     */
    public function deletedOnStart(string $searchId, CallFacts $facts, ResponseMeta $meta): SearchDeletedException
    {
        return new SearchDeletedException(
            Messages::deletedOnStart($searchId, $facts->identity),
            $facts->context($meta, null),
            $facts->idempotencyKey,
        );
    }

    /**
     * A search that was deleted while the call polled it.
     */
    public function deletedWhileWaiting(string $searchId, CallFacts $facts, ResponseMeta $meta): SearchDeletedException
    {
        return new SearchDeletedException(
            Messages::deletedWhileWaiting($searchId, $facts->identity),
            $facts->context($meta, null),
            $facts->idempotencyKey,
        );
    }

    /**
     * No response arrived after the retries.
     */
    public function noResponse(CallFacts $facts, ?\Throwable $cause, ?ResponseMeta $meta): ApiConnectionException
    {
        return new ApiConnectionException(
            $this->known($facts, $facts->identity, Messages::noResponse($facts->identity)),
            $facts->context($meta, null),
            $cause,
        );
    }

    /**
     * The last attempt timed out, after the retries.
     */
    public function timeout(CallFacts $facts, ?\Throwable $cause, ?ResponseMeta $meta): ApiTimeoutException
    {
        return new ApiTimeoutException(
            $this->known($facts, $facts->identity, Messages::timeout($facts->identity)),
            $facts->context($meta, null),
            $cause,
        );
    }

    /**
     * The caller's deadline passed before any response arrived, or before the first attempt.
     */
    public function deadlineTimeout(CallFacts $facts): ApiTimeoutException
    {
        return new ApiTimeoutException(
            Messages::deadlineTimeout($facts->identity, $facts->attempts),
            $facts->context(null, null),
        );
    }

    /**
     * The message of an error that performSearch() raises once its search exists, with the search's sentence added.
     *
     * The sentence goes before the request-ID sentence that ends every message.
     */
    private function known(CallFacts $facts, RequestIdentity $identity, string $message): string
    {
        if (!$facts->searchKnown || $facts->searchId === null) {
            return $message;
        }
        $suffix = $identity->suffix();

        return \substr($message, 0, -\strlen($suffix)).' '.Messages::searchKnown($facts->searchId).$suffix;
    }

    /**
     * A redirect, as an UnexpectedResponseException.
     */
    private function redirect(Response $response, CallFacts $facts): UnexpectedResponseException
    {
        $location = $response->header('Location');
        $meta = $response->meta($facts->idempotencyKey);
        $retryAfter = $response->retryAfter($this->clock->now());

        return new UnexpectedResponseException(
            $this->known($facts, $facts->identity, Messages::redirect($location, $facts->identity)),
            $response->status,
            $facts->context($meta, $retryAfter),
            $response->contentType(),
            Messages::excerpt($response->body),
            $location,
        );
    }

    /**
     * The exception of a classified error response, of the class the classification names.
     */
    private function make(
        Classification $classified,
        string $message,
        Response $response,
        ErrorContext $context,
        ?int $resumePage,
    ): ApiException {
        $type = $response->errorBody()->type();

        return match ($classified->class) {
            RateLimitException::class => new RateLimitException(
                $message,
                $type,
                $context,
                $resumePage,
                $response->status,
            ),
            MethodNotAllowedException::class => new MethodNotAllowedException($message, $context, $classified->allow),
            ValidationException::class => new ValidationException(
                $message,
                $context,
                $classified->fieldErrors,
                $response->status,
            ),
            ApiException::class => new ApiException(
                $message,
                $response->status,
                $type,
                $classified->retryable,
                $context,
                $type === null ? $response->contentType() : null,
                $type === null ? Messages::excerpt($response->body) : null,
            ),
            default => new ($classified->class)($message, $response->status, $type, $classified->retryable, $context),
        };
    }
}
