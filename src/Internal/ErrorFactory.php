<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ApiConnectionException;
use AlsoAsked\Api\Exception\ApiException;
use AlsoAsked\Api\Exception\ApiTimeoutException;
use AlsoAsked\Api\Exception\AuthenticationException;
use AlsoAsked\Api\Exception\BadRequestException;
use AlsoAsked\Api\Exception\IdempotencyKeyMismatchException;
use AlsoAsked\Api\Exception\InsufficientCreditsException;
use AlsoAsked\Api\Exception\InsufficientPlanException;
use AlsoAsked\Api\Exception\MethodNotAllowedException;
use AlsoAsked\Api\Exception\NotFoundException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Exception\SearchDeletedException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Exception\SearchWaitTimeoutException;
use AlsoAsked\Api\Exception\ServerException;
use AlsoAsked\Api\Exception\UnexpectedResponseException;
use AlsoAsked\Api\Exception\UnknownEndpointException;
use AlsoAsked\Api\Exception\ValidationException;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;

/**
 * Builds the SDK's errors from responses and failed attempts.
 *
 * @internal
 */
final class ErrorFactory
{
    /** Only these typed responses prove that no search exists under the key. */
    private const PROVES_NO_SEARCH = ['invalid_body', 'insufficient_credits', 'validation', 'idempotency_key_mismatch'];

    public function __construct(private readonly Clock $clock) {}

    /**
     * The body's `status` when it is a string, and the body when it is a JSON object.
     *
     * @return array{0: null|string, 1: null|array<array-key, mixed>}
     */
    public function typedBody(Response $response): array
    {
        try {
            $body = Decoder::json($response->body, $response->unsupportedEncoding);
        } catch (DecodeFailure) {
            return [null, null];
        }
        if (!\is_array($body) || ($body !== [] && array_is_list($body))) {
            return [null, null];
        }
        $status = $body['status'] ?? null;

        return [\is_string($status) ? $status : null, $body];
    }

    /**
     * The error for a response that isn't a success; the caller throws it.
     */
    public function forResponse(Response $response, Call $call, ?SearchState $state = null): AlsoAskedException
    {
        $identity = $call->identity();
        if ($response->status >= 300 && $response->status < 400) {
            return $this->unexpectedOrUnknown($response, $call, $identity, null);
        }
        [$bodyType, $body] = $this->typedBody($response);
        $retryAfter = $response->retryAfter($this->clock->now());
        $meta = $this->meta($response, $call->idempotencyKey);
        [$meta, $identity] = $this->withBodyRayId($meta, $identity, $body);
        $classified = $this->classify($response, $bodyType, $body);
        $typedMessage = $classified['message'];
        $class = $classified['class'];
        $message = ($typedMessage ?? $this->untypedMessage($response, $body, $retryAfter))
            .$this->waitSentence($class, $typedMessage, $response, $body, $retryAfter)
            .$identity->suffix();
        $state ??= $call->searchState;
        if ($state !== null) {
            $state->lastMeta = $meta;
            $state->lastIdentity = $identity;
        }
        $context = $this->context($meta, $identity, $call->attemptNumber, $call->idempotencyKey, $retryAfter, $call->searchId ?? $state?->searchId);
        $error = $this->make($class, $message, $response->status, $bodyType, $classified['retryable'], $context, $classified, $bodyType === null ? $response : null);
        if (
            $state !== null && $state->ambiguous && $call->idempotencyKey !== null
            && !\in_array($bodyType, self::PROVES_NO_SEARCH, true)
        ) {
            return $this->outcomeUnknown($state, $call->attemptNumber, $identity, $meta, $retryAfter, $error);
        }

        return $error;
    }

    /**
     * A redirect, or a 2xx body that doesn't decode.
     */
    public function unexpectedOrUnknown(Response $response, Call $call, RequestIdentity $identity, ?\Throwable $cause): AlsoAskedException
    {
        $state = $call->searchState;
        $error = $this->unexpected($response, $call, $identity, $cause);
        if (
            $response->status >= 300 && $response->status < 400
            && $state !== null && $state->ambiguous && $call->idempotencyKey !== null
        ) {
            return $this->outcomeUnknown(
                $state,
                $call->attemptNumber,
                $identity,
                $this->meta($response, $call->idempotencyKey),
                $response->retryAfter($this->clock->now()),
                $error,
            );
        }

        return $error;
    }

    public function unexpected(Response $response, Call $call, RequestIdentity $identity, ?\Throwable $cause): UnexpectedResponseException
    {
        if ($response->status >= 300 && $response->status < 400) {
            $location = $response->header('Location');
            $message = ($location !== null
                ? "The API redirected to {$location}; redirects are never followed."
                : 'The API redirected without a Location header; redirects are never followed.').$identity->suffix();
        } else {
            $state = $call->searchState;
            $message = Messages::decodeFailure(
                $response->status,
                $identity,
                $state !== null && $state->ambiguous ? $state->idempotencyKey : null,
                $response->unsupportedEncoding,
            );
        }
        $meta = $this->meta($response, $call->idempotencyKey);

        return $this->unexpectedFrom(
            $message,
            $response,
            $identity,
            $meta,
            $call->attemptNumber,
            $call->idempotencyKey,
            $response->header('Location'),
            $response->retryAfter($this->clock->now()),
            $call->searchState?->searchId,
            $cause,
        );
    }

    public function unexpectedFrom(
        string $message,
        Response $response,
        RequestIdentity $identity,
        ResponseMeta $meta,
        int $attempts,
        ?string $key,
        ?string $location = null,
        float|int|null $retryAfter = null,
        ?string $searchId = null,
        ?\Throwable $cause = null,
    ): UnexpectedResponseException {
        $error = new UnexpectedResponseException(
            $message,
            $response->status,
            $this->context($meta, $identity, $attempts, $key, $retryAfter, $searchId),
            $this->contentType($response),
            Messages::excerpt($response->body),
            $location,
            $cause,
        );

        return $error;
    }

    public function outcomeUnknown(
        SearchState $state,
        int $attempts,
        RequestIdentity $identity,
        ?ResponseMeta $meta,
        float|int|null $retryAfter,
        ?\Throwable $cause,
    ): SearchOutcomeUnknownException {
        return new SearchOutcomeUnknownException(
            Messages::outcomeUnknown($state->idempotencyKey, $state->firstSentAt, $state->conflictBudgetExhausted, $attempts, $identity),
            $state->idempotencyKey,
            $state->inputs,
            $state->firstSentAt,
            $this->context($meta, $identity, $attempts, $state->idempotencyKey, $retryAfter, $state->searchId),
            $cause,
        );
    }

    public function waitTimeout(
        string $searchId,
        ?string $key,
        ?Search $lastSearch,
        ?RequestIdentity $identity,
        ?ResponseMeta $meta,
        float|int|null $retryAfter = null,
        int $attempts = 0,
    ): SearchWaitTimeoutException {
        return new SearchWaitTimeoutException(
            Messages::waitTimeout($searchId, $identity),
            new ErrorContext(
                $meta?->requestId,
                $meta?->rayId,
                $meta?->credits,
                $meta?->rateLimit,
                $retryAfter,
                $searchId,
                $identity->requestIds ?? [],
                $identity->rayIds ?? [],
                $attempts,
                $key,
            ),
            $lastSearch,
            $key,
        );
    }

    public function deleted(string $searchId, ?string $key, RequestIdentity $identity, ResponseMeta $meta, bool $whileWaiting, int $attempts): SearchDeletedException
    {
        return new SearchDeletedException(
            Messages::deleted($searchId, $identity, $whileWaiting),
            $this->context($meta, $identity, $attempts, $key, null, $searchId),
            $key,
        );
    }

    /**
     * No response arrived (or a 2xx body broke) after the retries.
     */
    public function connection(Call $call, bool $timedOut, ?\Throwable $cause, ?ResponseMeta $meta): ApiConnectionException
    {
        $message = ($timedOut ? 'The request timed out.' : 'No response from the AlsoAsked API.').$call->identity()->suffix();
        $context = $this->context(
            $meta,
            $call->identity(),
            $call->attemptNumber,
            $call->idempotencyKey,
            null,
            $call->searchId ?? $call->searchState?->searchId,
        );

        return $timedOut ? new ApiTimeoutException($message, $context, $cause) : new ApiConnectionException($message, $context, $cause);
    }

    public function deadlineTimeout(Call $call): ApiTimeoutException
    {
        $context = $this->context(
            null,
            $call->identity(),
            $call->attemptNumber,
            $call->idempotencyKey,
            null,
            $call->searchId ?? $call->searchState?->searchId,
        );

        return new ApiTimeoutException("The call's deadline passed before a response arrived.".$call->identity()->suffix(), $context);
    }

    public function meta(Response $response, ?string $key): ResponseMeta
    {
        return $response->meta($key);
    }

    public function context(
        ?ResponseMeta $meta,
        RequestIdentity $identity,
        int $attempts,
        ?string $key,
        float|int|null $retryAfter,
        ?string $searchId,
    ): ErrorContext {
        return new ErrorContext(
            $meta?->requestId,
            $meta?->rayId,
            $meta?->credits,
            $meta?->rateLimit,
            $retryAfter,
            $searchId,
            $identity->requestIds,
            $identity->rayIds,
            $attempts,
            $key,
        );
    }

    /**
     * Rebuild a rate-limit error that carries the page to resume from.
     */
    public function withPage(RateLimitException $error, int $page): RateLimitException
    {
        return new RateLimitException(
            $error->getMessage(),
            $error->type,
            new ErrorContext(
                $error->requestId,
                $error->rayId,
                $error->credits,
                $error->rateLimit,
                $error->retryAfter,
                $error->searchId,
                $error->requestIds,
                $error->rayIds,
                $error->attempts,
                $error->idempotencyKey,
            ),
            $page,
        );
    }

    /**
     * @param array<array-key, mixed>|null $body
     *
     * @return array{0: ResponseMeta, 1: RequestIdentity}
     */
    private function withBodyRayId(ResponseMeta $meta, RequestIdentity $identity, ?array $body): array
    {
        $rayId = $body['ray_id'] ?? null;
        if ($meta->rayId !== null || !\is_string($rayId)) {
            return [$meta, $identity];
        }
        $meta = new ResponseMeta($meta->requestId, $rayId, $meta->credits, $meta->rateLimit, $meta->idempotencyKey, $meta->replayed);
        if ($identity->rayIds === []) {
            $identity = $identity->withRayIds([$rayId]);
        }

        return [$meta, $identity];
    }

    /**
     * @param array<array-key, mixed>|null $body
     *
     * @return array{class: class-string<ApiException>, retryable: bool, allow: null|string, fieldErrors: list<\AlsoAsked\Api\Model\FieldError>, message: null|string}
     */
    private function classify(Response $response, ?string $type, ?array $body): array
    {
        $retryable = $response->status >= 500 && $response->status !== 525 && $response->status !== 526;
        if ($type === null) {
            return [
                'class' => $response->status === 429 ? RateLimitException::class : ApiException::class,
                'retryable' => $response->status === 429 ? true : $retryable,
                'allow' => null,
                'fieldErrors' => [],
                'message' => null,
            ];
        }
        $class = match ($type) {
            'missing_api_key', 'api_access_disabled', 'invalid_api_key' => AuthenticationException::class,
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
            default => ApiException::class,
        };
        if ($type === 'rate_limit_exceeded' || $type === 'internal_server') {
            $retryable = true;
        } elseif ($class !== ApiException::class) {
            $retryable = false;
        }
        $message = $body['message'] ?? null;

        return [
            'class' => $class,
            'retryable' => $retryable,
            'allow' => $type === 'method_not_allowed' ? $response->header('Allow') : null,
            'fieldErrors' => $type === 'validation' ? Decoder::fieldErrors($body['errors'] ?? null) : [],
            'message' => \is_string($message) ? $message : null,
        ];
    }

    /**
     * @param class-string<ApiException>                                                                                                       $class
     * @param array{class: class-string<ApiException>, retryable: bool, allow: null|string, fieldErrors: list<\AlsoAsked\Api\Model\FieldError>, message: null|string} $classified
     */
    private function make(string $class, string $message, int $status, ?string $type, bool $retryable, ErrorContext $context, array $classified, ?Response $untyped): ApiException
    {
        return match ($class) {
            RateLimitException::class => new RateLimitException($message, $type, $context),
            MethodNotAllowedException::class => new MethodNotAllowedException($message, $context, $classified['allow']),
            ValidationException::class => new ValidationException($message, $context, $classified['fieldErrors']),
            ApiException::class => new ApiException(
                $message,
                $status,
                $type,
                $retryable,
                $context,
                $untyped === null ? null : $this->contentType($untyped),
                $untyped === null ? null : Messages::excerpt($untyped->body),
            ),
            default => new $class($message, $status, $type, $retryable, $context),
        };
    }

    private function contentType(Response $response): ?string
    {
        $value = $response->header('Content-Type');

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * @param array<array-key, mixed>|null $body
     */
    private function waitSentence(string $class, ?string $typedMessage, Response $response, ?array $body, float|int|null $retryAfter): string
    {
        if ($class === UnknownEndpointException::class) {
            return ' Check that the base URL includes the API version, for example https://alsoaskedapi.com/v1.1.';
        }
        if ($class !== RateLimitException::class || ($typedMessage === null && $this->statesWait($response, $body, $retryAfter))) {
            return '';
        }
        if ($retryAfter === null) {
            return ' The response had no Retry-After; wait before retrying.';
        }

        return ' Retry after '.(int) ceil($retryAfter).' seconds.';
    }

    /**
     * @param array<array-key, mixed>|null $body
     */
    private function statesWait(Response $response, ?array $body, float|int|null $retryAfter): bool
    {
        return $response->status === 429 && $retryAfter !== null && $body !== null && \is_int($body['status'] ?? null);
    }

    /**
     * @param array<array-key, mixed>|null $body
     */
    private function untypedMessage(Response $response, ?array $body, float|int|null $retryAfter): string
    {
        $status = $response->status;
        if ($response->unsupportedEncoding !== null) {
            return "The response used the Content-Encoding '{$response->unsupportedEncoding}', which this SDK can't decode.";
        }
        $contentType = $this->contentType($response);
        if ($body !== null) {
            if (\is_int($body['status'] ?? null)) {
                $code = $body['error_code'] ?? 'unknown';
                $ray = $response->header('CF-Ray') ?? $body['ray_id'] ?? 'unknown';
                $code = \is_scalar($code) ? (string) $code : 'unknown';
                $ray = \is_scalar($ray) ? (string) $ray : 'unknown';
                if ($status === 429 && $retryAfter !== null) {
                    return "Cloudflare returned error {$code} ({$status}). Ray ID {$ray}. Retry after ".(int) ceil($retryAfter).' seconds.';
                }

                return "Cloudflare returned error {$code} ({$status}). Ray ID {$ray}.";
            }
            $message = $body['message'] ?? null;
            if (\is_string($message)) {
                return $message;
            }
        }
        if ($status === 404 || $status === 405) {
            return "The AlsoAsked API didn't send this {$status} response. Check the base URL and the HTTP method.";
        }
        if ($status === 403) {
            return "The request was blocked before it reached the AlsoAsked API ({$status}, {$contentType}).";
        }
        if ($contentType === null) {
            return "The AlsoAsked API returned {$status} with an empty body.";
        }

        return "The AlsoAsked API returned {$status} with a {$contentType} body.";
    }
}
