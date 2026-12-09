<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ApiConnectionException;
use AlsoAsked\Api\Exception\ApiException;
use AlsoAsked\Api\Exception\ApiTimeoutException;
use AlsoAsked\Api\Exception\MethodNotAllowedException;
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
 * class
 * puts the two with the call's IDs into the exception.
 *
 * @internal
 */
final class ErrorFactory
{
    /**
     * The statuses and types of the typed responses that prove no search exists under the key: the status, then the
     * types of that status.
     */
    private const PROVES_NO_SEARCH = [
        400 => ['invalid_body'],
        402 => ['insufficient_credits'],
        422 => ['validation', 'idempotency_key_mismatch'],
    ];

    public function __construct(private readonly Clock $clock) {}

    /**
     * What an error response tells about its call, to keep for the wait timeout that may follow: its metadata, with the
     * Ray ID of the body when no header had one, and the request identity that goes with it.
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
     */
    public function forResponse(Response $response, CallFacts $facts, Observation $seen): AlsoAskedException
    {
        if (Status::isRedirect($response->status)) {
            return $this->redirect($response, $facts);
        }
        $retryAfter = $response->retryAfter($this->clock->now());
        $classified = ErrorClassifier::classify($response->status, $response->errorBody(), $response->header('Allow'));
        $facts = $facts->withIdentity($seen->identity);
        $type = $response->errorBody()->type();
        $error = $this->make(
            $classified,
            Messages::forResponse($classified->class, $classified->message, $response, $retryAfter, $seen->identity),
            $response,
            $facts->context($seen->meta, $retryAfter),
            $facts->resumePage,
        );
        $unknown = $facts->unknownOutcome;
        if ($unknown !== null && !\in_array($type, self::PROVES_NO_SEARCH[$response->status] ?? [], true)) {
            return $this->outcomeUnknown($facts, $unknown, $seen->meta, $retryAfter, $error);
        }

        return $error;
    }

    /**
     * A redirect: an UnexpectedResponseException, or the unknown outcome of a search that a redirect may have followed.
     */
    public function redirect(Response $response, CallFacts $facts): AlsoAskedException
    {
        $location = $response->header('Location');
        $meta = $response->meta($facts->idempotencyKey);
        $retryAfter = $response->retryAfter($this->clock->now());
        $error = new UnexpectedResponseException(
            Messages::redirect($location, $facts->identity),
            $response->status,
            $facts->context($meta, $retryAfter),
            $response->contentType(),
            Messages::excerpt($response->body),
            $location,
        );
        $unknown = $facts->unknownOutcome;

        return $unknown === null ? $error : $this->outcomeUnknown($facts, $unknown, $meta, $retryAfter, $error);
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
        return new UnexpectedResponseException(
            Messages::decodeFailure($response->status, $facts->identity, $resendKey, $response->unsupportedEncoding),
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
        return new ApiConnectionException(Messages::noResponse($facts->identity), $facts->context($meta, null), $cause);
    }

    /**
     * The last attempt timed out, after the retries.
     */
    public function timeout(CallFacts $facts, ?\Throwable $cause, ?ResponseMeta $meta): ApiTimeoutException
    {
        return new ApiTimeoutException(Messages::timeout($facts->identity), $facts->context($meta, null), $cause);
    }

    /**
     * The caller's deadline passed before any response arrived.
     */
    public function deadlineTimeout(CallFacts $facts): ApiTimeoutException
    {
        return new ApiTimeoutException(Messages::deadlineTimeout($facts->identity), $facts->context(null, null));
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
            RateLimitException::class => new RateLimitException($message, $type, $context, $resumePage),
            MethodNotAllowedException::class => new MethodNotAllowedException($message, $context, $classified->allow),
            ValidationException::class => new ValidationException($message, $context, $classified->fieldErrors),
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
