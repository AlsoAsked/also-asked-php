<?php

declare(strict_types=1);

namespace Examples\Jobs;

// snippet:start queue_job_laravel op.performSearch helper.newIdempotencyKey
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\SearchOptions;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Psr\Log\LoggerInterface;

final class RunSearch implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * performSearch() can block for 20 minutes, and a Laravel worker stops a job after 60 seconds by default.
     * Keep the queue connection's `retry_after` above this, or the job is redelivered while it still runs.
     */
    public int $timeout = 1500;

    /**
     * Keep the idempotency key with the job, so a retry or a redelivery can't charge twice.
     *
     * @param list<string> $terms
     */
    public function __construct(
        public readonly array $terms,
        public readonly string $key,
    ) {}

    /**
     * Create the key when the job is dispatched, not when it runs.
     *
     * @param list<string> $terms
     *
     * @throws ConfigurationException
     * @throws InvalidArgumentException
     */
    public static function enqueue(AlsoAskedClient $client, array $terms): void
    {
        self::dispatch($terms, $client->newIdempotencyKey());
    }

    /**
     * Run the search; an unknown outcome is thrown so the queue retries the job with the same key.
     *
     * @throws AlsoAskedException
     */
    public function handle(AlsoAskedClient $client, LoggerInterface $logger): void
    {
        try {
            $search = $client->performSearch($this->terms, new SearchOptions(idempotencyKey: $this->key));
        } catch (SearchOutcomeUnknownException $e) {
            $logger->warning('AlsoAsked search outcome unknown; retrying with the same key', ['key' => $this->key]);

            throw $e;
        }
        $logger->info("{$search->id}: {$search->status?->value}");
    }
}
// snippet:end
