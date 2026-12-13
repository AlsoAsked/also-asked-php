<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start wait_timeout helper.waitForSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\SearchWaitTimeoutException;

$client = AlsoAskedClient::fromEnv();
$search = $client->startSearch(['When to plant out broad beans?']);

try {
    // Production: waitTimeout: 1200; with 0 it reads the search once, then raises if it is still running.
    $search = $client->waitForSearch($search->id, waitTimeout: 0);
} catch (SearchWaitTimeoutException $e) {
    echo "Still running: {$e->searchId}\n";
    if ($e->searchId === null) {
        throw $e;
    }
    $search = $client->waitForSearch($e->searchId);
}
echo "Search {$search->id}: {$search->status?->value}\n";
// snippet:end
