<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start get_account op.getAccount
use AlsoAsked\Api\AlsoAskedClient;

$client = AlsoAskedClient::fromEnv();
$account = $client->getAccount();

echo "Plan: {$account->planType->value}\n";
echo "Credits: {$account->credits} (plan {$account->planCredits}, pay as you go {$account->payAsYouGoCredits})\n";
if ($account->meta->rateLimit !== null) {
    echo "Rate limit: {$account->meta->rateLimit->remaining} of {$account->meta->rateLimit->limit} left\n";
}
// snippet:end
