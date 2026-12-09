<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Time\Deadline;

/**
 * The retry policy as pure functions (plan section 2.6).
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
     * Classify one response.
     *
     * @param \Closure():float $draw
     */
    public static function classify(
        int $status,
        ?string $typedStatus,
        bool $isPost,
        bool $poll,
        ?float $retryAfter,
        int $retryNumber,
        int $conflictAttempt,
        float $maxRetryWait,
        \Closure $draw,
    ): Action {
        if ($status >= 200 && $status < 300) {
            return Action::done();
        }
        if ($status >= 300 && $status < 400) {
            return Action::raise();
        }
        if ($status === 409 && $isPost) {
            $raw = \max($retryAfter ?? 0.0, Defaults::CONFLICT_MINIMUM_WAIT) * 2 ** ($conflictAttempt - 1);

            return Action::retry(\min($raw, Defaults::CONFLICT_INTERVAL_CAP) + $draw(), ambiguous: true, conflict: true);
        }
        if ($status === 429) {
            if (!$poll && $retryAfter !== null && $retryAfter > $maxRetryWait) {
                return Action::raise();
            }
            $delay = $retryAfter !== null ? $retryAfter + $draw() : self::backoff($retryNumber, $draw());

            return Action::retry($delay, rateLimited: true);
        }
        if ($status >= 500 && $status !== 525 && $status !== 526) {
            return Action::retry(self::backoff($retryNumber, $draw()), ambiguous: $isPost && $typedStatus !== 'internal_server');
        }

        return Action::raise();
    }

    /**
     * Cut a sleep at the earliest active bound.
     *
     * @param array<null|Deadline> $bounds
     *
     * @return array{0: float, 1: bool} the sleep and whether a bound cut it short
     */
    public static function boundedDelay(float $delay, array $bounds): array
    {
        $remaining = Deadline::least($bounds);
        if ($remaining === null) {
            return [$delay, false];
        }
        if ($delay >= $remaining) {
            return [\max(0.0, $remaining), true];
        }

        return [$delay, false];
    }
}
