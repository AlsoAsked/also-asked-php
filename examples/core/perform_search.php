<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start perform_search op.performSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Language;
use AlsoAsked\Api\Enum\Region;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\SearchOptions;

$client = AlsoAskedClient::fromEnv();
$search = $client->performSearch(
    [
        'When to plant out broad beans?',
        'How to grow broad beans?',
        'When to harvest broad beans?',
    ],
    new SearchOptions(
        language: Language::En,
        region: Region::Gb,
        depth: 3,
        fresh: false,
        notifyWebhooks: true,
        coordinates: new Coordinates(latitude: 51.5072, longitude: -0.1276),
        idempotencyKey: $client->newIdempotencyKey(),
    ),
);

foreach ($search->queries as $query) {
    echo "{$query->term}: {$query->status->value}\n";
    if ($query->isSuccess()) {
        foreach ($query->resultsDepthFirst() as $result) {
            echo "  {$result->question}\n";
        }
    }
}
// snippet:end
