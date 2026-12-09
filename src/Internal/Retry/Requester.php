<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Decode\Decoder;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Error\ErrorFactory;
use AlsoAsked\Api\Internal\Http\BodyReader;
use AlsoAsked\Api\Internal\Http\BodyReadFailure;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Internal\Http\Transport\Transport;
use AlsoAsked\Api\Internal\Http\Transport\TransportCause;
use AlsoAsked\Api\Internal\Http\Transport\TransportFailure;
use AlsoAsked\Api\Internal\Operation\SearchContext;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Time\Deadline;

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
     * @throws AlsoAskedException
     */
    public function execute(CallSpec $spec): Completed
    {
        $log = new AttemptLog($spec, $this->seams->clock->now());
        while (true) {
            $this->raiseIfBounded($log);
            ++$log->attemptNumber;
            $timeout = $this->timeLimit($spec);
            $sent = $this->attempt($log, $timeout);
            $log->lastAttemptAt = $sent->sentAt;
            $response = $sent->response;
            if ($response !== null) {
                $log->record($response);
                $log->lastResponseAt = $response->arrivedAt;
            }
            if ($response !== null) {
                $outcome = $this->handleResponse($log, $sent, $response, $timeout);
                if ($outcome instanceof Completed) {
                    return $outcome;
                }
                if ($outcome === Outcome::Retry) {
                    continue;
                }
            }
            $this->retryConnection($log, $sent, $response);
        }
    }

    /**
     * @throws AlsoAskedException
     */
    private function handleResponse(AttemptLog $log, Sent $sent, Response $response, float $timeout): Completed|Outcome
    {
        if ($sent->error === null) {
            if ($this->needsDeleteConfirmation($log, $response) && $this->confirmDeleted($log, $timeout)) {
                return $this->finish($log, $response);
            }
            $action = $this->classify($log, $response);
            if ($action->kind === ActionKind::Done) {
                return $this->finish($log, $response);
            }
            if ($action->kind === ActionKind::Retry) {
                $this->retry($log, $action, $response);

                return Outcome::Retry;
            }

            throw $this->responseError($log, $response);
        }
        if ($response->status >= 300) {
            $action = $this->classify($log, $response);
            if ($action->kind === ActionKind::Retry) {
                $this->retry($log, $action, $response);

                return Outcome::Retry;
            }

            throw $this->responseError($log, $response);
        }

        return Outcome::Interrupted;
    }

    private function responseError(AttemptLog $log, Response $response): AlsoAskedException
    {
        $seen = $this->errors->observe($response, $log);
        $log->lastMeta = $seen->meta;

        return $this->errors->forResponse($response, $log, $seen);
    }

    private function finish(AttemptLog $log, Response $response): Completed
    {
        return new Completed(
            $response,
            $response->meta($log->spec->idempotencyKey),
            $log->identity(),
            $log->attemptNumber,
            $log->ambiguous,
            $log->conflictBudgetExhausted,
        );
    }

    private function classify(AttemptLog $log, Response $response): Action
    {
        [$typed] = $this->errors->typedBody($response);
        $spec = $log->spec;

        return Policy::classify(
            $response->status,
            $typed,
            $spec->isPost(),
            $spec->poll,
            $response->retryAfter($this->seams->clock->now()),
            $log->retryNumber + 1,
            $log->conflictAttempt + 1,
            $spec->limits->maxRetryWait,
            fn (): float => $this->seams->draw(),
        );
    }

    /**
     * @throws AlsoAskedException
     */
    private function retry(AttemptLog $log, Action $action, Response $response): void
    {
        $spec = $log->spec;
        $log->lastFailureRetryable = !$action->rateLimited;
        if ($action->ambiguous) {
            $log->markAmbiguous();
            $log->markAsync();
        }
        if ($action->conflict) {
            ++$log->conflictAttempt;
            if ($spec->conflictDeadline?->expired() === true) {
                $log->conflictBudgetExhausted = true;
            }
        } elseif (!($spec->poll && $action->rateLimited)) {
            ++$log->retryNumber;
            if ($log->retryNumber > $spec->limits->maxRetries) {
                throw $this->responseError($log, $response);
            }
        }
        // Only a 409's sleep is cut at the conflict budget; 429 and backoff sleeps answer to the wait timeout and the
        // deadline alone.
        $bounds = [$spec->deadline, $spec->waitDeadline];
        if ($action->conflict) {
            $bounds[] = $spec->conflictDeadline;
        }
        [$sleep, $cut] = Policy::boundedDelay($action->delay, $bounds);
        $this->seams->clock->sleep($sleep);
        if ($cut) {
            if ($action->conflict) {
                $log->conflictBudgetExhausted = true;
            }

            throw $this->deadlineExpired($log, $response);
        }
    }

    /**
     * @throws AlsoAskedException
     */
    private function retryConnection(AttemptLog $log, Sent $sent, ?Response $response): void
    {
        $spec = $log->spec;
        $log->markAmbiguous();
        $log->lastFailureRetryable = true;
        $this->raiseIfBounded($log);
        if ($log->retryNumber >= $spec->limits->maxRetries) {
            throw $this->connectionError($log, $sent);
        }
        ++$log->retryNumber;
        [$sleep, $cut] = Policy::boundedDelay(
            Policy::backoff($log->retryNumber, $this->seams->draw()),
            [$spec->deadline, $spec->waitDeadline],
        );
        $this->seams->clock->sleep($sleep);
        if ($cut) {
            throw $this->deadlineExpired($log, $response);
        }
        $log->markAsync();
    }

    /**
     * The seconds one attempt may take: the request timeout, cut at the time the call has left.
     */
    private function timeLimit(CallSpec $spec): float
    {
        $limit = Deadline::least([$spec->deadline, $spec->waitDeadline]);
        $timeout = $limit === null ? $spec->limits->requestTimeout : \min($spec->limits->requestTimeout, \max(0.0, $limit));

        return \max(0.001, $timeout);
    }

    private function attempt(AttemptLog $log, float $timeout): Sent
    {
        $spec = $log->spec;
        $clock = $this->seams->clock;
        $limit = Deadline::least([$spec->deadline, $spec->waitDeadline]);
        $body = $spec->body;
        if ($spec->isPost() && $spec->search !== null) {
            $async = $log->sendsAsync();
            if ($spec->asyncDecider !== null && !$async) {
                $async = ($spec->asyncDecider)($timeout);
            }
            $body = [...($body ?? []), 'async' => $async];
            if ($async && $spec->limits->timeoutIsDefault) {
                $timeout = \min($timeout, Defaults::REQUEST_TIMEOUT_OTHER);
            }
        }
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $this->config->userAgent,
            'X-Api-Key' => $this->config->apiKey(),
        ];
        if (\function_exists('inflate_init')) {
            $headers['Accept-Encoding'] = 'gzip';
        }
        $json = null;
        if ($spec->isPost()) {
            $headers['Content-Type'] = 'application/json';
            if ($spec->idempotencyKey !== null) {
                $headers['Idempotency-Key'] = $spec->idempotencyKey;
            }
            $json = \json_encode($body ?? new \stdClass(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }
        $request = new Request(
            $spec->method,
            $this->config->baseUrl.$spec->target,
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
            return new Sent(null, $failure->timedOut, TransportCause::of($failure->getPrevious() ?? $failure), $sentAt);
        }

        try {
            $response = $this->reader->read($reply, [$spec->deadline, $spec->waitDeadline]);
        } catch (BodyReadFailure $failure) {
            return new Sent($failure->response, $failure->timedOut, TransportCause::of($failure->getPrevious() ?? $failure), $sentAt);
        }

        return new Sent($response, false, null, $sentAt);
    }

    /**
     * Whether a 404 on a retried DELETE may only mean that an earlier attempt already deleted the search.
     */
    private function needsDeleteConfirmation(AttemptLog $log, Response $response): bool
    {
        $spec = $log->spec;

        return $spec->method === 'DELETE'
            && $response->status === 404
            && $log->attemptNumber > 1
            && $log->lastFailureRetryable
            && $spec->deleteSearchId !== null
            && $this->errors->typedBody($response)[0] === 'not_found';
    }

    private function confirmDeleted(AttemptLog $log, float $timeout): bool
    {
        $spec = $log->spec;
        $id = $spec->deleteSearchId ?? '';
        $confirm = CallSpec::get("/search/{$id}", "/search/{$id}", new Limits($timeout, false, 0, $spec->limits->maxRetryWait), $spec->deadline);

        try {
            $done = $this->execute($confirm);
            $wire = Decoder::json($done->response->body, $done->response->unsupportedEncoding);

            return \is_array($wire) && ($wire['deleted'] ?? null) === true;
        } catch (AlsoAskedException|DecodeFailure) {
            return false;
        }
    }

    /**
     * @throws AlsoAskedException
     */
    private function raiseIfBounded(AttemptLog $log): void
    {
        foreach ([$log->spec->deadline, $log->spec->waitDeadline] as $bound) {
            if ($bound?->expired() === true) {
                throw $this->deadlineExpired($log, null);
            }
        }
    }

    private function deadlineExpired(AttemptLog $log, ?Response $response): AlsoAskedException
    {
        $spec = $log->spec;
        $search = $spec->search;
        $key = $log->ambiguousKey();
        if ($search !== null && $key !== null) {
            return $this->outcomeUnknown($log, $search, $key, $response, null);
        }
        $knownId = $spec->searchId;
        if ($knownId !== null) {
            $meta = $response !== null ? $response->meta($spec->idempotencyKey) : $log->lastMeta;

            return $this->errors->waitTimeout(
                $knownId,
                $spec->idempotencyKey,
                $spec->search?->lastSearch,
                $log->attemptNumber > 0 ? $log->identity() : null,
                $meta,
                $response?->retryAfter($this->seams->clock->now()),
                $log->attemptNumber,
            );
        }
        if ($response !== null && $response->status === 429) {
            return $this->responseError($log, $response);
        }

        return $this->errors->deadlineTimeout($log);
    }

    private function connectionError(AttemptLog $log, Sent $sent): AlsoAskedException
    {
        $spec = $log->spec;
        $search = $spec->search;
        $key = $log->ambiguousKey();
        if ($spec->isPost() && $search !== null && $key !== null) {
            $cause = $this->errors->connection($log, $sent->timedOut, $sent->error, null);

            return $this->outcomeUnknown($log, $search, $key, $sent->response, $cause);
        }
        $meta = $sent->response?->meta($spec->idempotencyKey);

        return $this->errors->connection($log, $sent->timedOut, $sent->error, $meta);
    }

    private function outcomeUnknown(AttemptLog $log, SearchContext $search, string $key, ?Response $response, ?\Throwable $cause): AlsoAskedException
    {
        return $this->errors->outcomeUnknown(
            $log,
            $search,
            $key,
            $log->identity(),
            $response?->meta($key),
            $response?->retryAfter($this->seams->clock->now()),
            $cause,
        );
    }
}
