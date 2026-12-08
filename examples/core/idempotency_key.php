<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start idempotency_key helper.newIdempotencyKey
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\SearchOptions;

$client = AlsoAskedClient::fromEnv();
$key = $client->newIdempotencyKey();
echo "Stored the key with the job\n";

$search = $client->performSearch(
    ['When to plant out broad beans?'],
    new SearchOptions(idempotencyKey: $key),
);
echo "Search {$search->id}: {$search->status?->value}\n";
// snippet:end
