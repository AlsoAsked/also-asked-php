<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start iterate_searches helper.iterateSearches
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\RateLimitException;

// Production: leave maxRetryWait at its default; 0 throws at the first rate limit to show
// the resume below.
$client = AlsoAskedClient::fromEnv(maxRetryWait: 0);
$page = 1;
$seen = [];

while (true) {
    try {
        foreach ($client->iterateSearches(page: $page, count: 2) as $summary) {
            if (isset($seen[$summary->id])) {
                continue;
            }
            $seen[$summary->id] = true;
            echo "{$summary->id}: ", $summary->isDeleted() ? 'deleted' : $summary->status?->value, "\n";
        }

        break;
    } catch (RateLimitException $e) {
        echo "Rate limited; retry after {$e->retryAfter} seconds\n";
        if ($e->page === null) {
            throw $e;
        }
        usleep((int) (($e->retryAfter ?? 1) * 1_000_000));
        $page = $e->page;
    }
}
// snippet:end
