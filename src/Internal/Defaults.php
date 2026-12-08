<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * The defaults and limits of contract/defaults.json, in seconds unless the name says otherwise.
 *
 * @internal
 */
final class Defaults
{
    public const VERSION = '2.0.0';
    public const LIVE_BASE_URL = 'https://alsoaskedapi.com/v1.1';
    public const SANDBOX_BASE_URL = 'https://sandbox.alsoaskedapi.com/v1.1';
    public const REQUEST_TIMEOUT_SYNC_POST = 130.0;
    public const REQUEST_TIMEOUT_OTHER = 30.0;
    public const MAX_RETRIES = 2;
    public const MAX_RETRY_WAIT = 60.0;
    public const WAIT_TIMEOUT = 1200.0;
    public const BACKOFF_BASE = 1.0;
    public const BACKOFF_CAP = 8.0;
    public const CONFLICT_MINIMUM_WAIT = 1.0;
    public const CONFLICT_INTERVAL_CAP = 30.0;
    public const START_SEARCH_CONFLICT_BUDGET = 15.0;
    public const BODY_INACTIVITY_LIMIT = 30.0;
    public const SERVER_SYNCHRONOUS_WAIT = 90.0;
    public const ASYNC_FIRST_MARGIN = 10.0;
    public const POLL_GAPS = [5.0, 10.0, 20.0, 40.0];
    public const POLL_INTERVAL = 60.0;
    public const BODY_EXCERPT_LENGTH = 500;
    public const WEBHOOK_MAX_BODY_BYTES = 1_073_741_824;
    public const WEBHOOK_TOLERANCE = 300;
    public const IDEMPOTENCY_KEY_RETENTION = 86_400;
    public const IDEMPOTENCY_KEY_CLAIM_TIMEOUT = 360;
    public const ITERATE_SEARCHES_COUNT = 100;

    private function __construct() {}

    /**
     * The values the conformance construction check compares with defaults.json.
     *
     * @return array<string, mixed>
     */
    public static function dump(): array
    {
        return [
            'requestTimeout' => [
                'synchronousPerformSearchPost' => self::REQUEST_TIMEOUT_SYNC_POST,
                'other' => self::REQUEST_TIMEOUT_OTHER,
            ],
            'maxRetries' => self::MAX_RETRIES,
            'maxRetryWait' => self::MAX_RETRY_WAIT,
            'waitTimeout' => self::WAIT_TIMEOUT,
            'backoffBase' => self::BACKOFF_BASE,
            'backoffCap' => self::BACKOFF_CAP,
            'retryAfterJitter' => [0, 1],
            'conflictMinimumWait' => self::CONFLICT_MINIMUM_WAIT,
            'conflictIntervalCap' => self::CONFLICT_INTERVAL_CAP,
            'startSearchConflictBudget' => self::START_SEARCH_CONFLICT_BUDGET,
            'bodyInactivityLimit' => self::BODY_INACTIVITY_LIMIT,
            'serverSynchronousWait' => self::SERVER_SYNCHRONOUS_WAIT,
            'asyncFirstMargin' => self::ASYNC_FIRST_MARGIN,
            'pollGaps' => self::POLL_GAPS,
            'pollInterval' => self::POLL_INTERVAL,
            'bodyExcerptLength' => self::BODY_EXCERPT_LENGTH,
            'webhookMaxBodyBytes' => self::WEBHOOK_MAX_BODY_BYTES,
            'webhookTolerance' => self::WEBHOOK_TOLERANCE,
            'idempotencyKeyRetention' => self::IDEMPOTENCY_KEY_RETENTION,
            'idempotencyKeyClaimTimeout' => self::IDEMPOTENCY_KEY_CLAIM_TIMEOUT,
            'iterateSearchesCount' => self::ITERATE_SEARCHES_COUNT,
        ];
    }
}
