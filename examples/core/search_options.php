<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start search_options op.performSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Language;
use AlsoAsked\Api\Enum\Region;
use AlsoAsked\Api\SearchOptions;

$client = AlsoAskedClient::fromEnv();
$search = $client->performSearch(
    ['When to plant out broad beans?', 'How to grow broad beans?'],
    new SearchOptions(language: Language::En, region: Region::Gb, depth: 3),
);
echo "Search {$search->id}: {$search->status?->value}\n";
// snippet:end
