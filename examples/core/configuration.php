<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start configuration ctor.fromEnv op.getAccount
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;

// maxRetries: 0 turns the automatic retries off, for example in a test; the default is 2.
$client = AlsoAskedClient::fromEnv(environment: Environment::Sandbox, maxRetries: 0);
echo "Credits: {$client->getAccount()->credits}\n";
// snippet:end
