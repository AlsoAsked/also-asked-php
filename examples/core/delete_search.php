<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start delete_search op.deleteSearch
use AlsoAsked\Api\AlsoAskedClient;

$searchId = '9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba';

$client = AlsoAskedClient::fromEnv();
$meta = $client->deleteSearch($searchId);

echo "Deleted; request ID {$meta->requestId}\n";
// snippet:end
