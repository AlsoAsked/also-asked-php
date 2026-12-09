<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start get_search op.getSearch helper.Search.isComplete helper.Search.isDeleted helper.Search.resultsDepthFirst helper.Result.resultsDepthFirst
use AlsoAsked\Api\AlsoAskedClient;

$searchId = '9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba';

$client = AlsoAskedClient::fromEnv();
$search = $client->getSearch($searchId);

if ($search->isDeleted()) {
    echo "Search {$search->id} was deleted\n";

    return;
}
if (!$search->isComplete()) {
    echo "Search {$search->id} is still running\n";

    return;
}

foreach ($search->queries as $query) {
    foreach ($query->resultsDepthFirst() as $result) {
        echo "{$result->question}\n";
    }
}
// snippet:end
