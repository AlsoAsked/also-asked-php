<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start bulk_search op.performSearch helper.waitForSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\SearchOptions;

$terms = array_map(static fn (int $number): string => "how to grow broad beans {$number}", range(0, 999));

// About 1,000 terms in batches of 100; stop at a rate limit longer than the SDK waits out.
$client = AlsoAskedClient::fromEnv();

foreach (array_chunk($terms, 100) as $index => $batch) {
    try {
        $search = $client->startSearch($batch, new SearchOptions(notifyWebhooks: false));
        $completed = $client->waitForSearch($search->id, waitTimeout: 300);
    } catch (RateLimitException $e) {
        echo "Rate limited at batch {$index}; retry after {$e->retryAfter}\n";

        break;
    }
    echo "Batch {$index}: {$completed->id} {$completed->status?->value}\n";
    if ($completed->meta?->rateLimit !== null) {
        echo "  {$completed->meta->rateLimit->remaining} requests left\n";
    }
}
// snippet:end
