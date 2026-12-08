<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Model\ResponseMeta;

/**
 * Sends one logical request through the retry policy: attempts, backoff, 429 and 409 waits, deadlines and the DELETE
 * confirmation. It raises the contract's error when the request fails.
 *
 * @internal
 */
final class Requester
{
    private BodyReader $reader;

    public function __construct(
        private readonly Config $config,
        private readonly Transport $transport,
        private readonly Seams $seams,
        private readonly ErrorFactory $errors,
    ) {
        $this->reader = new BodyReader($seams->clock, $seams->bodyInactivityLimit);
    }

    /**
     * @return array{0: Response, 1: ResponseMeta}
     *
     * @throws AlsoAskedException
     */
    public function execute(Call $call): array
    {
        while (true) {
            $this->raiseIfBounded($call);
            ++$call->attemptNumber;
            $sent = $this->attempt($call);
            $call->lastAttemptAt = $sent->sentAt;
            $response = $sent->response;
            if ($response !== null) {
                $call->record($response);
                $call->lastResponseAt = $response->arrivedAt;
                $this->rememberIdentity($call);
                $outcome = $this->handleResponse($call, $sent, $response);
                if ($outcome === true) {
                    continue;
                }
                if ($outcome !== null) {
                    return $outcome;
                }
            }
            $this->rememberIdentity($call);
            $this->retryConnection($call, $sent, $response);
        }
    }

    /**
     * @return null|array{0: Response, 1: ResponseMeta}|true
     *
     * @throws AlsoAskedException
     */
    private function handleResponse(Call $call, Sent $sent, Response $response): array|true|null
    {
        if ($sent->error === null) {
            if ($sent->confirmedDeleted) {
                return $this->finish($call, $response);
            }
            $action = $this->classify($call, $response);
            if ($action->kind === Action::DONE) {
                return $this->finish($call, $response);
            }
            if ($action->kind === Action::RETRY) {
                $this->retry($call, $action, $response);

                return true;
            }

            throw $this->errors->forResponse($response, $call);
        }
        if ($response->status >= 300) {
            $action = $this->classify($call, $response);
            if ($action->kind === Action::RETRY) {
                $this->retry($call, $action, $response);

                return true;
            }

            throw $this->errors->forResponse($response, $call);
        }

        return null;
    }

    /**
     * @return array{0: Response, 1: ResponseMeta}
     */
    private function finish(Call $call, Response $response): array
    {
        $response->requestIds = $call->requestIds;
        $response->rayIds = $call->rayIds;
        $response->attempts = $call->attemptNumber;
        $this->rememberIdentity($call);

        return [$response, $response->meta($call->idempotencyKey)];
    }

    private function classify(Call $call, Response $response): Action
    {
        [$typed] = $this->errors->typedBody($response);

        return Policy::classify(
            $response->status,
            $typed,
            $call->isPost,
            $call->poll,
            $response->retryAfter($this->seams->clock->now()),
            $call->retryNumber + 1,
            $call->conflictAttempt + 1,
            $call->maxRetryWait,
            fn (): float => $this->seams->draw(),
        );
    }

    /**
     * @throws AlsoAskedException
     */
    private function retry(Call $call, Action $action, Response $response): void
    {
        $call->lastFailureRetryable = !$action->rateLimited;
        if ($action->ambiguous) {
            $call->markAmbiguous();
            $call->markAsync();
        }
        if ($action->conflict) {
            ++$call->conflictAttempt;
            $state = $call->searchState;
            if ($state !== null) {
                $state->conflictSeen = true;
                if ($call->conflictDeadline?->expired() === true) {
                    $state->conflictBudgetExhausted = true;
                }
            }
        } elseif (!($call->poll && $action->rateLimited)) {
            ++$call->retryNumber;
            if ($call->retryNumber > $call->maxRetries) {
                throw $this->errors->forResponse($response, $call);
            }
        }
        // Only a 409's sleep is cut at the conflict budget; 429 and backoff sleeps answer to the wait timeout and the
        // deadline alone.
        $bounds = [$call->deadline, $call->waitDeadline];
        if ($action->conflict) {
            $bounds[] = $call->conflictDeadline;
        }
        [$sleep, $cut] = Policy::boundedDelay($action->delay, $bounds);
        $this->seams->clock->sleep($sleep);
        if ($cut) {
            if ($action->conflict && $call->searchState !== null) {
                $call->searchState->conflictBudgetExhausted = true;
            }

            throw $this->deadlineExpired($call, $response);
        }
    }

    /**
     * @throws AlsoAskedException
     */
    private function retryConnection(Call $call, Sent $sent, ?Response $response): void
    {
        $call->markAmbiguous();
        $call->lastFailureRetryable = true;
        $this->raiseIfBounded($call);
        if ($call->retryNumber >= $call->maxRetries) {
            throw $this->connectionError($call, $sent);
        }
        ++$call->retryNumber;
        [$sleep, $cut] = Policy::boundedDelay(
            Policy::backoff($call->retryNumber, $this->seams->draw()),
            [$call->deadline, $call->waitDeadline],
        );
        $this->seams->clock->sleep($sleep);
        if ($cut) {
            throw $this->deadlineExpired($call, $response);
        }
        $call->markAsync();
    }

    private function attempt(Call $call): Sent
    {
        $clock = $this->seams->clock;
        $limit = Deadline::least([$call->deadline, $call->waitDeadline]);
        $timeout = $limit === null ? $call->requestTimeout : \min($call->requestTimeout, \max(0.0, $limit));
        $timeout = \max(0.001, $timeout);
        $body = $call->body;
        $state = $call->searchState;
        if ($call->isPost && $state !== null) {
            $async = $state->asyncRetry || $state->asyncFirst;
            if ($call->asyncDecider !== null && !$async) {
                $async = ($call->asyncDecider)($timeout);
            }
            $body = [...($body ?? []), 'async' => $async];
            if ($async && $call->timeoutIsDefault) {
                $timeout = \min($timeout, Defaults::REQUEST_TIMEOUT_OTHER);
            }
        }
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $this->config->userAgent,
            'X-Api-Key' => $this->config->apiKey,
        ];
        if (\function_exists('inflate_init')) {
            $headers['Accept-Encoding'] = 'gzip';
        }
        $json = null;
        if ($call->isPost) {
            $headers['Content-Type'] = 'application/json';
            if ($call->idempotencyKey !== null) {
                $headers['Idempotency-Key'] = $call->idempotencyKey;
            }
            $json = \json_encode($body ?? new \stdClass(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }
        $request = new Request(
            $call->method,
            $this->config->baseUrl.$call->target,
            $headers,
            $json,
            $timeout,
            $this->seams->bodyInactivityLimit,
            $limit,
        );

        $sentAt = $clock->now();

        try {
            $reply = $this->transport->send($request);
        } catch (TransportFailure $failure) {
            return new Sent(null, $failure->timedOut, $failure->getPrevious() ?? $failure, $sentAt);
        }

        try {
            $response = $this->reader->read($reply, [$call->deadline, $call->waitDeadline]);
        } catch (BodyReadFailure $failure) {
            return new Sent($failure->response, $failure->timedOut, $failure->getPrevious() ?? $failure, $sentAt);
        }
        if ($this->needsDeleteConfirmation($call, $response)) {
            return new Sent($response, false, null, $sentAt, $this->confirmDeleted($call, $timeout));
        }

        return new Sent($response, false, null, $sentAt);
    }

    private function needsDeleteConfirmation(Call $call, Response $response): bool
    {
        return $call->method === 'DELETE'
            && $response->status === 404
            && $call->attemptNumber > 1
            && $call->lastFailureRetryable
            && $call->deleteSearchId !== null
            && $this->errors->typedBody($response)[0] === 'not_found';
    }

    private function confirmDeleted(Call $call, float $timeout): bool
    {
        $id = $call->deleteSearchId ?? '';
        $confirm = new Call(
            'GET',
            "/search/{$id}",
            "/search/{$id}",
            $timeout,
            false,
            0,
            $call->maxRetryWait,
            deadline: $call->deadline,
        );

        try {
            [$response] = $this->execute($confirm);
            $wire = Decoder::json($response->body, $response->unsupportedEncoding);

            return \is_array($wire) && ($wire['deleted'] ?? null) === true;
        } catch (AlsoAskedException|DecodeFailure) {
            return false;
        }
    }

    private function rememberIdentity(Call $call): void
    {
        if ($call->searchState !== null) {
            $call->searchState->lastIdentity = $call->identity();
        }
    }

    /**
     * @throws AlsoAskedException
     */
    private function raiseIfBounded(Call $call): void
    {
        foreach ([$call->deadline, $call->waitDeadline] as $bound) {
            if ($bound?->expired() === true) {
                throw $this->deadlineExpired($call, null);
            }
        }
    }

    private function deadlineExpired(Call $call, ?Response $response): AlsoAskedException
    {
        $state = $call->searchState;
        if ($state !== null && ($state->ambiguous || $call->ambiguous)) {
            return $this->outcomeUnknown($call, $state, $response, null);
        }
        $knownId = $call->searchId ?? $state?->searchId;
        if ($knownId !== null) {
            $meta = $response !== null ? $response->meta($call->idempotencyKey) : $state?->lastMeta;

            return $this->errors->waitTimeout(
                $knownId,
                $call->idempotencyKey,
                $state?->lastSearch,
                $call->attemptNumber > 0 ? $call->identity() : null,
                $meta,
                $response?->retryAfter($this->seams->clock->now()),
                $call->attemptNumber,
            );
        }
        if ($response !== null && $response->status === 429) {
            return $this->errors->forResponse($response, $call);
        }

        return $this->errors->deadlineTimeout($call);
    }

    private function connectionError(Call $call, Sent $sent): AlsoAskedException
    {
        $state = $call->searchState;
        if ($call->isPost && $state !== null && $call->ambiguous) {
            $cause = $this->errors->connection($call, $sent->timedOut, $sent->error, null);

            return $this->outcomeUnknown($call, $state, $sent->response, $cause);
        }
        $meta = $sent->response?->meta($call->idempotencyKey);

        return $this->errors->connection($call, $sent->timedOut, $sent->error, $meta);
    }

    private function outcomeUnknown(Call $call, SearchState $state, ?Response $response, ?\Throwable $cause): AlsoAskedException
    {
        return $this->errors->outcomeUnknown(
            $state,
            $call->attemptNumber,
            $call->identity(),
            $response?->meta($state->idempotencyKey),
            $response?->retryAfter($this->seams->clock->now()),
            $cause,
        );
    }
}
