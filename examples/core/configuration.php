<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start configuration ctor.fromEnv op.getAccount
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;

$client = AlsoAskedClient::fromEnv(environment: Environment::Sandbox, maxRetries: 0);
echo "Credits: {$client->getAccount()->credits}\n";
// snippet:end
