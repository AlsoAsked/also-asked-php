<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Error;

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
use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Decode\Decoder;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Internal\Operation\SearchContext;
use AlsoAsked\Api\Internal\Retry\AttemptLog;
use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;

/**
 * Builds the SDK's errors from responses and failed attempts.
 *
 * @internal
 */
final class ErrorFactory
{
    /** Only these typed responses prove that no search exists under the key: the status, then the types of that status. */
    private const PROVES_NO_SEARCH = [400 => ['invalid_body'], 402 => ['insufficient_credits'], 422 => ['validation', 'idempotency_key_mismatch']];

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
        if (!\is_array($body) || ($body !== [] && \array_is_list($body))) {
            return [null, null];
        }
        $status = $body['status'] ?? null;

        return [\is_string($status) ? $status : null, $body];
    }

    /**
     * What the error response for this call tells, to keep for the wait timeout that may follow.
     */
    public function observe(Response $response, AttemptLog $log): Observation
    {
        [, $body] = $this->typedBody($response);
        [$meta, $identity] = $this->withBodyRayId($response->meta($log->spec->idempotencyKey), $log->identity(), $body);

        return new Observation($meta, $identity);
    }

    /**
     * The error for a response that isn't a success; the caller throws it.
     */
    public function forResponse(Response $response, AttemptLog $log, Observation $seen): AlsoAskedException
    {
        if ($response->status >= 300 && $response->status < 400) {
            return $this->unexpectedOrUnknown($response, $log, $log->identity(), null);
        }
        [$bodyType, $body] = $this->typedBody($response);
        $retryAfter = $response->retryAfter($this->clock->now());
        $meta = $seen->meta;
        $identity = $seen->identity;
        $classified = $this->classify($response, $bodyType, $body);
        $typedMessage = $classified->message;
        $class = $classified->class;
        $message = ($typedMessage ?? $this->untypedMessage($response, $body, $retryAfter))
            .$this->waitSentence($class, $typedMessage, $response, $body, $retryAfter)
            .$identity->suffix();
        $spec = $log->spec;
        $search = $spec->search;
        $context = $this->context($meta, $identity, $log->attemptNumber, $spec->idempotencyKey, $retryAfter, $spec->searchId);
        $error = $this->make($classified, $message, $response->status, $bodyType, $context, $spec->resumePage, $bodyType === null ? $response : null);
        $key = $log->ambiguousKey();
        if ($search !== null && $key !== null && !\in_array($bodyType, self::PROVES_NO_SEARCH[$response->status] ?? [], true)) {
            return $this->outcomeUnknown($log, $search, $key, $identity, $meta, $retryAfter, $error);
        }

        return $error;
    }

    /**
     * A redirect, or a 2xx body that doesn't decode.
     */
    public function unexpectedOrUnknown(Response $response, AttemptLog $log, RequestIdentity $identity, ?\Throwable $cause): AlsoAskedException
    {
        $search = $log->spec->search;
        $error = $this->unexpected($response, $log, $identity, $cause);
        $key = $log->ambiguousKey();
        if ($response->status >= 300 && $response->status < 400 && $search !== null && $key !== null) {
            return $this->outcomeUnknown(
                $log,
                $search,
                $key,
                $identity,
                $response->meta($log->spec->idempotencyKey),
                $response->retryAfter($this->clock->now()),
                $error,
            );
        }

        return $error;
    }

    public function unexpected(Response $response, AttemptLog $log, RequestIdentity $identity, ?\Throwable $cause): UnexpectedResponseException
    {
        $location = $response->header('Location');
        $message = ($location !== null
            ? "The API redirected to {$location}; redirects are never followed."
            : 'The API redirected without a Location header; redirects are never followed.').$identity->suffix();
        $meta = $response->meta($log->spec->idempotencyKey);

        return $this->unexpectedFrom(
            $message,
            $response,
            $identity,
            $meta,
            $log->attemptNumber,
            $log->spec->idempotencyKey,
            $response->header('Location'),
            $response->retryAfter($this->clock->now()),
            $log->spec->searchId,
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
        return new UnexpectedResponseException(
            $message,
            $response->status,
            $this->context($meta, $identity, $attempts, $key, $retryAfter, $searchId),
            $this->contentType($response),
            Messages::excerpt($response->body),
            $location,
            $cause,
        );
    }

    public function outcomeUnknown(
        AttemptLog $log,
        SearchContext $search,
        string $key,
        RequestIdentity $identity,
        ?ResponseMeta $meta,
        float|int|null $retryAfter,
        ?\Throwable $cause,
    ): SearchOutcomeUnknownException {
        $attempts = $log->attemptNumber;

        return new SearchOutcomeUnknownException(
            Messages::outcomeUnknown($key, $search->firstSentAt, $log->conflictBudgetExhausted, $attempts, $identity),
            $key,
            $search->inputs,
            $search->firstSentAt,
            $this->context($meta, $identity, $attempts, $key, $retryAfter, $log->spec->searchId),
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
    public function connection(AttemptLog $log, bool $timedOut, ?\Throwable $cause, ?ResponseMeta $meta): ApiConnectionException
    {
        $message = ($timedOut ? 'The request timed out.' : 'No response from the AlsoAsked API.').$log->identity()->suffix();
        $context = $this->context(
            $meta,
            $log->identity(),
            $log->attemptNumber,
            $log->spec->idempotencyKey,
            null,
            $log->spec->searchId,
        );

        return $timedOut ? new ApiTimeoutException($message, $context, $cause) : new ApiConnectionException($message, $context, $cause);
    }

    public function deadlineTimeout(AttemptLog $log): ApiTimeoutException
    {
        $context = $this->context(
            null,
            $log->identity(),
            $log->attemptNumber,
            $log->spec->idempotencyKey,
            null,
            $log->spec->searchId,
        );

        return new ApiTimeoutException("The call's deadline passed before a response arrived.".$log->identity()->suffix(), $context);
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
     * @param null|array<array-key, mixed> $body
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
     * @param null|array<array-key, mixed> $body
     */
    private function classify(Response $response, ?string $type, ?array $body): Classification
    {
        $retryable = $response->status >= 500 && $response->status !== 525 && $response->status !== 526;
        if ($type === null) {
            return new Classification(
                $response->status === 429 ? RateLimitException::class : ApiException::class,
                $response->status === 429 ? true : $retryable,
                null,
                [],
                null,
            );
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

        return new Classification(
            $class,
            $retryable,
            $type === 'method_not_allowed' ? $response->header('Allow') : null,
            $type === 'validation' ? Decoder::fieldErrors($body['errors'] ?? null) : [],
            \is_string($message) ? $message : null,
        );
    }

    private function make(Classification $classified, string $message, int $status, ?string $type, ErrorContext $context, ?int $resumePage, ?Response $untyped): ApiException
    {
        $class = $classified->class;

        return match ($class) {
            RateLimitException::class => new RateLimitException($message, $type, $context, $resumePage),
            MethodNotAllowedException::class => new MethodNotAllowedException($message, $context, $classified->allow),
            ValidationException::class => new ValidationException($message, $context, $classified->fieldErrors),
            ApiException::class => new ApiException(
                $message,
                $status,
                $type,
                $classified->retryable,
                $context,
                $untyped === null ? null : $this->contentType($untyped),
                $untyped === null ? null : Messages::excerpt($untyped->body),
            ),
            default => new $class($message, $status, $type, $classified->retryable, $context),
        };
    }

    private function contentType(Response $response): ?string
    {
        $value = $response->header('Content-Type');

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * @param null|array<array-key, mixed> $body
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

        return ' Retry after '.(int) \ceil($retryAfter).' seconds.';
    }

    /**
     * @param null|array<array-key, mixed> $body
     */
    private function statesWait(Response $response, ?array $body, float|int|null $retryAfter): bool
    {
        return $response->status === 429 && $retryAfter !== null && $body !== null && \is_int($body['status'] ?? null);
    }

    /**
     * @param null|array<array-key, mixed> $body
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
                    return "Cloudflare returned error {$code} ({$status}). Ray ID {$ray}. Retry after ".(int) \ceil($retryAfter).' seconds.';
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
            return 'The request was blocked before it reached the AlsoAsked API ('.$status.', '.($contentType ?? 'no content type').').';
        }
        if ($contentType === null) {
            return "The AlsoAsked API returned {$status} with an empty body.";
        }

        return "The AlsoAsked API returned {$status} with a {$contentType} body.";
    }
}
