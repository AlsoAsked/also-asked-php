<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start rate_limits op.getAccount
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\RateLimitException;

// The client waits out a 429 that asks for 60 seconds or less, then reads the budget from the response headers.
$client = AlsoAskedClient::fromEnv(maxRetryWait: 60);

try {
    $account = $client->getAccount();
} catch (RateLimitException $e) {
    echo "Rate limited; retry after {$e->retryAfter} seconds\n";

    throw $e;
}

if ($account->meta->rateLimit !== null) {
    $rate = $account->meta->rateLimit;
    echo "{$rate->remaining} of {$rate->limit} requests left\n";
}
echo "Credits: {$account->credits}\n";
// snippet:end
