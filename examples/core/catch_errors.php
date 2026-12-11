<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start catch_errors op.performSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception as AlsoAsked;

$client = AlsoAskedClient::fromEnv();

try {
    $search = $client->performSearch(['how to make cold brew']);
    echo "Search {$search->id} is complete\n";
} catch (AlsoAsked\InsufficientCreditsException) {
    echo "Out of credits\n";
} catch (AlsoAsked\RateLimitException $e) {
    echo "Rate limited; retry after {$e->retryAfter} seconds\n";
} catch (AlsoAsked\ValidationException $e) {
    foreach ($e->fieldErrors as $fieldError) {
        echo "{$fieldError->field}: {$fieldError->message}\n";
    }
} catch (AlsoAsked\AlsoAskedException $e) {
    echo $e->getMessage(), ' (request ID ', $e->requestId ?? 'none', ")\n";
}
// snippet:end
