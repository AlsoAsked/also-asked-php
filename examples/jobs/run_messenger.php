<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use AlsoAsked\Api\AlsoAskedClient;
use Examples\Jobs\RunSearchHandler;
use Examples\Jobs\RunSearchMessage;
use Psr\Log\AbstractLogger;

// Calls the Messenger handler once, with no transport or worker: the message carries the key it was dispatched with.
$logger = new class extends AbstractLogger {
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if ($level === 'info') {
            echo $message, "\n";
        }
    }
};

$client = AlsoAskedClient::fromEnv(maxRetries: 0);
$handler = new RunSearchHandler($client, $logger);
$handler(new RunSearchMessage(['When to plant out broad beans?'], $client->newIdempotencyKey()));
