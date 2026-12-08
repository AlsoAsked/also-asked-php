<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start list_searches op.listSearches helper.SearchSummary.isDeleted
use AlsoAsked\Api\AlsoAskedClient;

$client = AlsoAskedClient::fromEnv();
$page = $client->listSearches(page: 1, count: 4);

foreach ($page->results as $summary) {
    if ($summary->isDeleted()) {
        echo "{$summary->id}: deleted\n";
    } else {
        echo "{$summary->id}: {$summary->status?->value} ", implode(' | ', $summary->terms), "\n";
    }
}
echo "Page {$page->page} of {$page->total} searches\n";
if ($page->meta->rateLimit !== null) {
    echo "Rate limit remaining: {$page->meta->rateLimit->remaining}\n";
}
// snippet:end
