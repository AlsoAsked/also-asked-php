<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start start_and_wait op.startSearch helper.waitForSearch
use AlsoAsked\Api\AlsoAskedClient;

$client = AlsoAskedClient::fromEnv();
$pending = $client->startSearch(['When to plant out broad beans?']);
echo "Started {$pending->id}\n";

$search = $client->waitForSearch($pending->id, waitTimeout: 120);
echo "{$search->id}: {$search->status?->value}\n";
// snippet:end
