<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start idempotency_key helper.newIdempotencyKey
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\SearchOptions;

$client = AlsoAskedClient::fromEnv();
$terms = ['When to plant out broad beans?'];

// Once, when you create the job. Store it with the job.
$key = $client->newIdempotencyKey();

// Each time the job runs. A repeat returns the search the key created and doesn't charge again.
$search = $client->performSearch($terms, new SearchOptions(idempotencyKey: $key));
echo "Search {$search->id}: {$search->status?->value}\n";
// snippet:end
