<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start safe_resend op.performSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\SearchOptions;

// Production: leave maxRetries at its default; 0 shows the unknown outcome at once.
$client = AlsoAskedClient::fromEnv(maxRetries: 0);

try {
    $search = $client->performSearch(['When to plant out broad beans?']);
} catch (SearchOutcomeUnknownException $e) {
    // The key replays the search for 24 hours; after that a resend would start, and charge, a new one.
    if (new DateTimeImmutable() >= $e->retryBefore) {
        throw $e;
    }
    echo "Outcome unknown; resending with the same key\n";
    $sent = $e->searchInputs->options;
    $search = $client->performSearch(
        $e->searchInputs->terms,
        new SearchOptions(
            language: $sent?->language,
            region: $sent?->region,
            depth: $sent?->depth,
            fresh: $sent?->fresh,
            notifyWebhooks: $sent?->notifyWebhooks,
            coordinates: $sent?->coordinates,
            idempotencyKey: $e->idempotencyKey,
        ),
    );
}
echo "Search {$search->id}: {$search->status?->value}\n";
// snippet:end
