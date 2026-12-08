<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start timeouts_and_cancellation op.performSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\SearchOptions;

$terms = ['When to plant out broad beans?'];
$client = AlsoAskedClient::fromEnv();

// Created before the call, so it survives a timeout.
$key = $client->newIdempotencyKey();
$options = new SearchOptions(idempotencyKey: $key);

// Production: leave requestTimeout at its default; 0.001 exercises the timeout path here.
$impatient = AlsoAskedClient::fromEnv(requestTimeout: 0.001, maxRetries: 0);

try {
    $impatient->performSearch($terms, $options, deadline: 30);
} catch (SearchOutcomeUnknownException $e) {
    echo 'Outcome unknown; the error carries the key: ', $e->idempotencyKey === $key ? 'true' : 'false', "\n";
}

$search = $client->performSearch($terms, $options);
echo "Search {$search->id}: {$search->status?->value}\n";
// snippet:end
