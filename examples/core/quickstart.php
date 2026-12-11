<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start quickstart ctor.fromEnv op.performSearch helper.Query.isSuccess helper.Query.resultsDepthFirst
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\SearchOptions;

$client = AlsoAskedClient::fromEnv();
$search = $client->performSearch(['how to brew coffee'], new SearchOptions(language: 'en', region: 'gb'));

foreach ($search->queries as $query) {
    echo $query->term, "\n";
    if (!$query->isSuccess()) {
        echo "  status: {$query->status->value}\n";
    }
    foreach ($query->resultsDepthFirst() as $result) {
        echo "  {$result->question}\n";
    }
}
echo 'Credits left: ', $search->meta->credits ?? 'unknown', "\n";
// snippet:end
