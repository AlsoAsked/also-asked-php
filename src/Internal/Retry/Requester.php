<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ApiConnectionException;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Decode\SearchHydrator;
use AlsoAsked\Api\Internal\Error\CallFacts;
use AlsoAsked\Api\Internal\Error\ErrorFactory;
use AlsoAsked\Api\Internal\Http\BodyReader;
use AlsoAsked\Api\Internal\Http\BodyReadFailure;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Internal\Http\Transport\RequestBuildFailure;
use AlsoAsked\Api\Internal\Http\Transport\Transport;
use AlsoAsked\Api\Internal\Http\Transport\TransportCause;
use AlsoAsked\Api\Internal\Http\Transport\TransportFailure;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Model\ResponseMeta;

/**
 * Sends one logical request through the retry policy.
 *
 * That covers attempts, backoff, 429 and 409 waits, deadlines and the DELETE confirmation. It raises the contract's
 * error when the request fails.
 *
 * @internal
 */
final class Requester
{
    private readonly BodyReader $reader;

    /**
     * A requester over a client's configuration, transport and seams.
     */
    public function __construct(
        private readonly Config $config,
        private readonly Transport $transport,
        private readonly Seams $seams,
        private readonly ErrorFactory $errors,
    ) {
        $this->reader = new BodyReader($seams->clock, $seams->bodyInactivityLimit);
    }

    /**
     * Send a call until it succeeds or its error is raised.
     *
     * @throws AlsoAskedException
     */
    public function execute(Call $call): Completed
    {
        $log = new AttemptLog($call, $this->seams->clock->now());
        while (true) {
            $this->raiseIfBounded($log);
            $log->beginAttempt();
            $this->config->log(\sprintf('Request attempt %d: %s %s', $log->attempts(), $call->method(), $call->path()));
            $timeout = $this->timeLimit($log);
            $sent = $this->attempt($log, $timeout);
            $log->recordSent($sent);
            if ($sent->response === null) {
                $this->config->log(\sprintf(
                    'Attempt %d: %s %s got no response%s',
                    $log->attempts(),
                    $call->method(),
                    $call->path(),
                    $sent->timedOut ? ' (timeout)' : '',
                ));
                $this->retryConnection($log, $sent);

                continue;
            }
            $this->config->log(\sprintf(
                'Response to attempt %d: %s %s returned HTTP %d',
                $log->attempts(),
                $call->method(),
                $call->path(),
                $sent->response->status,
            ));
            $done = $this->handleResponse($log, $sent, $sent->response, $timeout);
            if ($done !== null) {
                return $done;
            }
        }
    }

    /**
     * Decide what a response means for the call: finished, send again after the wait, or its error.
     *
     * @throws AlsoAskedException
     */
    private function handleResponse(AttemptLog $log, Sent $sent, Response $response, float $timeout): ?Completed
    {
        $broken = $sent->error !== null;
        if ($broken && $response->status < 300) {
            $this->retryConnection($log, $sent);

            return null;
        }
        if (!$broken && $this->confirmsDeletion($log, $response, $timeout)) {
            return $this->finish($log, $response);
        }
        $action = $this->classify($log, $response);
        if (!$broken && $action->kind === Action::DONE) {
            return $this->finish($log, $response);
        }
        if ($action->kind === Action::RETRY) {
            $this->retry($log, $action, $response);

            return null;
        }

        throw $this->responseError($log, $response);
    }

    /**
     * The error of a response.
     */
    private function responseError(AttemptLog $log, Response $response): AlsoAskedException
    {
        $facts = $log->facts();
        $seen = $this->errors->observe($response, $facts);

        return $this->errors->forResponse($response, $facts, $seen);
    }

    /**
     * The result of a call whose last response was a success.
     */
    private function finish(AttemptLog $log, Response $response): Completed
    {
        return new Completed(
            $response,
            $response->meta($log->call()->idempotencyKey()),
            $log->identity(),
            $log->attempts(),
            $log->call()->searchKnown(),
        );
    }

    /**
     * What the retry policy makes of a response, given what the call has spent so far.
     */
    private function classify(AttemptLog $log, Response $response): Action
    {
        return Policy::classify(
            $response,
            $log->call(),
            $log->tries(),
            $response->retryAfter($this->seams->clock->now()),
            fn (): float => $this->canRetry($log, $response) ? $this->seams->draw() : 0.0,
        );
    }

    /**
     * Whether a response could be followed by another attempt, so that a delay needs its jitter.
     *
     * An attempt that ends the call draws nothing: no retry left, or a bound that had already passed when its response
     * arrived.
     */
    private function canRetry(AttemptLog $log, Response $response): bool
    {
        $call = $log->call();

        return !$call->bounds()->expired() && match (true) {
            Policy::isConflict($response, $call) => $call->conflictBound()?->expired() !== true,
            $call->waitsOutRateLimit() && $response->status === 429 => true,
            default => $log->retries() < $call->limits()->maxRetries,
        };
    }

    /**
     * Spend the retry that a response asks for.
     *
     * It waits out the response's delay, and raises the error when the budget or the bounds run out.
     *
     * @throws AlsoAskedException
     */
    private function retry(AttemptLog $log, Action $action, Response $response): void
    {
        if (!$action->rateLimited) {
            $log->retryableFailure();
        }
        if ($action->ambiguous) {
            $log->markAmbiguous();
            $log->markAsync();
        }
        $this->spend($log, $action, $response);
        $call = $log->call();
        $this->config->log(\sprintf(
            'Retrying %s %s after HTTP %d in %.3F seconds',
            $call->method(),
            $call->path(),
            $response->status,
            $action->delay,
        ));
        $this->pause($log, $action, $response);
    }

    /**
     * Count the conflict wait or the retry that a response uses up, and raise its error when the retries ran out.
     *
     * @throws AlsoAskedException
     */
    private function spend(AttemptLog $log, Action $action, Response $response): void
    {
        $call = $log->call();
        if ($action->conflict) {
            $log->countConflict();

            return;
        }
        if ($call->waitsOutRateLimit() && $action->rateLimited) {
            return;
        }
        if ($log->countRetry() > $call->limits()->maxRetries) {
            throw $this->responseError($log, $response);
        }
    }

    /**
     * Sleep the delay of an action, cut at the bounds, and raise the deadline error when a bound cut it.
     *
     * Only a 409's sleep is cut at the conflict budget; 429 and backoff sleeps answer to the wait timeout and the
     * deadline alone.
     *
     * @throws AlsoAskedException
     */
    private function pause(AttemptLog $log, Action $action, Response $response): void
    {
        $call = $log->call();
        $bounds = $action->conflict ? $call->bounds()->with($call->conflictBound()) : $call->bounds();
        [$sleep, $cut] = $bounds->boundedDelay($action->delay);
        $this->seams->clock->sleep($sleep);
        if (!$cut) {
            if ($bounds->expired()) {
                throw $this->deadlineExpired($log, $response);
            }

            return;
        }

        throw $this->deadlineExpired($log, $response);
    }

    /**
     * Retry after an attempt that got no usable response, or raise the connection error when the retries ran out.
     *
     * @throws AlsoAskedException
     */
    private function retryConnection(AttemptLog $log, Sent $sent): void
    {
        $call = $log->call();
        $log->markAmbiguous();
        $log->retryableFailure();
        $this->raiseIfBounded($log);
        if ($log->retries() >= $call->limits()->maxRetries) {
            throw $this->connectionError($log, $sent);
        }
        $retry = $log->countRetry();
        $delay = Policy::backoff($retry, $this->seams->draw());
        $this->config->log(\sprintf(
            'Retrying %s %s after a failed attempt in %.3F seconds',
            $call->method(),
            $call->path(),
            $delay,
        ));
        [$sleep, $cut] = $call->bounds()->boundedDelay($delay);
        $this->seams->clock->sleep($sleep);
        if ($cut) {
            throw $this->deadlineExpired($log, $sent->response);
        }
        $log->markAsync();
    }

    /**
     * The seconds one attempt may take: the request timeout, cut at the time the call has left.
     */
    private function timeLimit(AttemptLog $log): float
    {
        $limit = $this->attemptBounds($log)->remaining();
        $requestTimeout = $log->call()->limits()->requestTimeout;
        $timeout = $limit === null ? $requestTimeout : \min($requestTimeout, \max(0.0, $limit));

        return \max(0.001, $timeout);
    }

    /**
     * The bounds an attempt answers to: the first attempt's own, then the call's.
     *
     * The first GET of a wait leaves out the wait timeout, so that it is sent and read in full.
     */
    private function attemptBounds(AttemptLog $log): CallBounds
    {
        return $log->attempts() <= 1 ? $log->call()->firstAttemptBounds() : $log->call()->bounds();
    }

    /**
     * Send one attempt and read its response, as a Sent that holds whichever of the two failed.
     *
     * @throws ConfigurationException when the request cannot be built
     */
    private function attempt(AttemptLog $log, float $timeout): Sent
    {
        $call = $log->call();
        $request = $this->request($log, $call->payload($timeout, $log));
        $sentAt = $this->seams->clock->now();

        $buildFailure = null;

        try {
            $reply = $this->transport->send($request);
        } catch (RequestBuildFailure $failure) {
            $buildFailure = $failure;
        } catch (TransportFailure $failure) {
            return new Sent(
                null,
                $failure->timedOut,
                TransportCause::of($failure->getPrevious() ?? $failure, $this->config->apiKey()),
                $sentAt,
            );
        }
        if ($buildFailure !== null) {
            throw new ConfigurationException(
                $buildFailure->getMessage(),
                TransportCause::fromDescription(
                    $buildFailure->causeClass,
                    $buildFailure->causeMessage,
                    $buildFailure->causeCode,
                    $this->config->apiKey(),
                ),
            );
        }

        try {
            return new Sent($this->reader->read($reply, $this->attemptBounds($log)), false, null, $sentAt);
        } catch (BodyReadFailure $failure) {
            $cause = TransportCause::of($failure->getPrevious() ?? $failure, $this->config->apiKey());

            return new Sent($failure->response, $failure->timedOut, $cause, $sentAt);
        }
    }

    /**
     * The HTTP request of one attempt of a call.
     */
    /**
     * The HTTP request of one attempt of a call.
     *
     * @param array{json: null|string, headers: array<string, string>, timeout: float} $payload
     */
    private function request(AttemptLog $log, array $payload): Request
    {
        $call = $log->call();
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $this->config->userAgent,
            'X-Api-Key' => $this->config->apiKey(),
        ];
        if (\function_exists('inflate_init')) {
            $headers['Accept-Encoding'] = 'gzip';
        }

        return new Request(
            $call->method(),
            $this->config->baseUrl.$call->target(),
            [...$headers, ...$payload['headers']],
            $payload['json'],
            $payload['timeout'],
            $this->seams->bodyInactivityLimit,
            $this->attemptBounds($log)->remaining(),
        );
    }

    /**
     * Whether a 404 on a retried DELETE only means that an earlier attempt already deleted the search.
     *
     * A read of the search confirms it.
     */
    private function confirmsDeletion(AttemptLog $log, Response $response, float $timeout): bool
    {
        $confirmation = $log->call()->confirmation($timeout);

        return $confirmation !== null
            && $response->status === 404
            && $log->attempts() > 1
            && $log->hadRetryableFailure()
            && $response->errorBody()->type() === 'not_found'
            && $this->isDeleted($confirmation);
    }

    /**
     * Whether a read of the search finds it deleted; a read that fails or doesn't decode finds nothing.
     */
    private function isDeleted(Call $read): bool
    {
        try {
            $done = $this->execute($read);

            return SearchHydrator::isDeleted($done->response->json());
        } catch (AlsoAskedException|DecodeFailure) {
            return false;
        }
    }

    /**
     * Raise the deadline error when a bound of the call has run out.
     *
     * @throws AlsoAskedException
     */
    private function raiseIfBounded(AttemptLog $log): void
    {
        $bounds = $log->attempts() === 0 ? $log->call()->firstAttemptBounds() : $log->call()->bounds();
        if ($bounds->expired()) {
            throw $this->deadlineExpired($log, null);
        }
    }

    /**
     * The error for a bound that ran out.
     *
     * It is the unknown outcome of a search that may exist, the wait timeout of a search being polled, a rate limit, or
     * a plain deadline timeout.
     */
    private function deadlineExpired(AttemptLog $log, ?Response $response): AlsoAskedException
    {
        $facts = $log->facts();
        $unknown = $facts->unknownOutcome;
        $retryAfter = $response?->retryAfter($this->seams->clock->now());
        $seen = $response === null ? null : $this->errors->observe($response, $facts);
        if ($unknown !== null) {
            $meta = $seen;

            return $this->errors->outcomeUnknown($facts, $unknown, $meta, $retryAfter, $this->lastCause($log));
        }
        $call = $log->call();
        $searchId = $call->searchId();
        if ($searchId !== null) {
            return $this->errors->waitTimeout($searchId, $log->waitFacts($facts, $seen, $retryAfter));
        }
        if ($response !== null && $response->status === 429) {
            return $this->responseError($log, $response);
        }

        return $this->errors->deadlineTimeout($facts);
    }

    /**
     * The error the last attempt ended with, the cause of an unknown outcome that a bound ended.
     */
    private function lastCause(AttemptLog $log): ?AlsoAskedException
    {
        $last = $log->lastSent();
        $response = $last?->response;
        $facts = $log->facts();
        if ($response !== null && $response->status >= 300) {
            return $this->errors->responseOnly($response, $facts, $this->errors->observe($response, $facts));
        }
        $complete = $response !== null && $last?->error === null;

        return $last === null || $complete ? null : $this->connection($facts, $last, null);
    }

    /**
     * The error for an attempt that got no usable response after the retries.
     *
     * It is the unknown outcome of a search that may exist, or a connection or timeout error.
     */
    private function connectionError(AttemptLog $log, Sent $sent): AlsoAskedException
    {
        $facts = $log->facts();
        $call = $log->call();
        $unknown = $facts->unknownOutcome;
        if ($call->createsSearch() && $unknown !== null) {
            $response = $sent->response;

            return $this->errors->outcomeUnknown(
                $facts,
                $unknown,
                $response?->meta($unknown->key),
                $response?->retryAfter($this->seams->clock->now()),
                $this->connection($facts, $sent, null),
            );
        }

        return $this->connection($facts, $sent, $sent->response?->meta($call->idempotencyKey()));
    }

    /**
     * A timeout or a no-response error, by how the last attempt failed.
     */
    private function connection(CallFacts $facts, Sent $sent, ?ResponseMeta $meta): ApiConnectionException
    {
        return $sent->timedOut
            ? $this->errors->timeout($facts, $sent->error, $meta)
            : $this->errors->noResponse($facts, $sent->error, $meta);
    }
}
