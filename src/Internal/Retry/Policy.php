<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Internal\Http\Status;

/**
 * The retry policy as pure functions, from the contract's "Retries, timeouts and deadlines" section.
 *
 * @internal
 */
final class Policy
{
    private function __construct() {}

    /**
     * The jittered exponential backoff of a retry, from the 1-based retry number and a draw in [0, 1).
     */
    public static function backoff(int $retryNumber, float $draw): float
    {
        $cap = \min(Defaults::BACKOFF_CAP, Defaults::BACKOFF_BASE * 2 ** ($retryNumber - 1));

        return $cap * (0.5 + 0.5 * $draw);
    }

    /**
     * Classify one response of a call.
     *
     * @param int $retry the 1-based number of the next retry
     * @param int $conflict the 1-based number of the next conflict wait
     * @param int $rateLimit the 1-based number of the next 429 wait
     * @param null|float $retryAfter seconds from the response's `Retry-After`, or null
     * @param \Closure():float $draw a jitter in [0, 1), asked once for each delay that has one
     */
    public static function classify(
        Response $response,
        Call $call,
        int $retry,
        int $conflict,
        int $rateLimit,
        ?float $retryAfter,
        \Closure $draw,
    ): Action {
        $status = $response->status;
        if (Status::isSuccess($status)) {
            return Action::done();
        }
        if (self::isConflict($response, $call)) {
            return self::conflict($conflict, $retryAfter, $draw);
        }
        if ($status === 429) {
            return self::rateLimited($call, $rateLimit, $retryAfter, $draw);
        }
        if (Status::isTransientServerError($status)) {
            $delay = self::backoff($retry, $draw());
            $created = $call->createsSearch() && $response->errorBody()->type() !== 'internal_server';

            return $created ? Action::retryMaybeCreated($delay) : Action::retry($delay);
        }

        return Action::raise();
    }

    /**
     * Whether a response is the API's own 409 for a key that another request holds: only that one is waited out.
     */
    public static function isConflict(Response $response, Call $call): bool
    {
        return $response->status === 409
            && $call->createsSearch()
            && $response->errorBody()->type() === 'idempotency_key_in_progress';
    }

    /**
     * Wait for the request that holds the idempotency key.
     *
     * The wait is the Retry-After, doubling at each wait up to a cap, with jitter.
     *
     * @param \Closure():float $draw
     */
    private static function conflict(int $conflict, ?float $retryAfter, \Closure $draw): Action
    {
        $raw = \max($retryAfter ?? 0.0, Defaults::CONFLICT_MINIMUM_WAIT) * 2 ** ($conflict - 1);

        return Action::retryMaybeCreated(\min($raw, Defaults::CONFLICT_INTERVAL_CAP) + $draw());
    }

    /**
     * Wait out a 429.
     *
     * The wait is the Retry-After with jitter, or the backoff when there is none; a call that isn't a poll refuses a
     * wait longer than its `maxRetryWait`.
     *
     * @param \Closure():float $draw
     */
    private static function rateLimited(Call $call, int $rateLimit, ?float $retryAfter, \Closure $draw): Action
    {
        if (!$call->waitsOutRateLimit() && $retryAfter !== null && $retryAfter > $call->limits()->maxRetryWait) {
            return Action::raise();
        }
        $delay = $retryAfter !== null ? $retryAfter + $draw() : self::backoff($rateLimit, $draw());

        return Action::retry($delay);
    }
}
