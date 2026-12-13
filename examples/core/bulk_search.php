<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start bulk_search op.startSearch helper.waitForSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Exception\SearchWaitTimeoutException;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\SearchOptions;

/**
 * Starts one batch; after an unknown outcome, sends it once more with the same key, so it can't start twice.
 *
 * @param list<string> $batch
 *
 * @throws AlsoAskedException
 */
function startBatch(AlsoAskedClient $client, array $batch): Search
{
    try {
        return $client->startSearch($batch, new SearchOptions(notifyWebhooks: false));
    } catch (SearchOutcomeUnknownException $e) {
        return $client->startSearch($batch, new SearchOptions(notifyWebhooks: false, idempotencyKey: $e->idempotencyKey));
    }
}

$terms = array_map(static fn (int $number): string => "how to grow broad beans {$number}", range(0, 999));

// About 1,000 terms in batches of 100; stop at a rate limit longer than the SDK waits out.
$client = AlsoAskedClient::fromEnv();
$stillRunning = [];

foreach (array_chunk($terms, 100) as $index => $batch) {
    try {
        $started = startBatch($client, $batch);
    } catch (RateLimitException $e) {
        echo "Rate limited at batch {$index}; start again from it after {$e->retryAfter} seconds\n";

        break;
    }

    try {
        $completed = $client->waitForSearch($started->id);
    } catch (SearchWaitTimeoutException) {
        // The batch is still running: keep its ID, and get it later with getSearch().
        $stillRunning[] = $started->id;

        continue;
    }
    echo "Batch {$index}: {$completed->id} {$completed->status?->value}\n";
    if ($completed->meta?->rateLimit !== null) {
        echo "  {$completed->meta->rateLimit->remaining} requests left\n";
    }
}
if ($stillRunning !== []) {
    echo 'Still running: '.implode(', ', $stillRunning)."\n";
}
// snippet:end
