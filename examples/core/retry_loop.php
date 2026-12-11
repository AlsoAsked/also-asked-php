<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start retry_loop op.performSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\ApiException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\SearchOptions;

$terms = ['When to plant out broad beans?'];
// The loop below does the retrying, so the client's own retries are off.
$client = AlsoAskedClient::fromEnv(maxRetries: 0);
$options = new SearchOptions(idempotencyKey: $client->newIdempotencyKey());
$search = null;

for ($attempt = 0; $attempt < 3; ++$attempt) {
    try {
        $search = $client->performSearch($terms, $options);

        break;
    } catch (SearchOutcomeUnknownException $e) {
        if ($attempt === 2) {
            throw $e;
        }
        echo 'Attempt ', $attempt + 1, " had an unknown outcome; resending with the same key\n";
        sleep(2 ** $attempt);
    } catch (ApiException $e) {
        if (!$e->retryable || $attempt === 2) {
            throw $e;
        }
        echo 'Attempt ', $attempt + 1, " failed; retryable\n";
        sleep(2 ** $attempt);
    }
}

if ($search !== null) {
    echo "Search {$search->id}: {$search->status?->value}\n";
}
// snippet:end
