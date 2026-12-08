<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use AlsoAsked\Api\AlsoAskedClient;
use Examples\Jobs\RunSearch;
use Psr\Log\AbstractLogger;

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
$job = new RunSearch(['When to plant out broad beans?'], $client->newIdempotencyKey());
$job->handle($client, $logger);
