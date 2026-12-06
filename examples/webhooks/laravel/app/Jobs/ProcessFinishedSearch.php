<?php

declare(strict_types=1);

namespace App\Jobs;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\SearchStatus;
use AlsoAsked\Api\Exception\AlsoAskedException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Psr\Log\LoggerInterface;

/**
 * Fetches a search the webhook handler queued and stores its questions.
 */
final class ProcessFinishedSearch implements ShouldQueue
{
    use Queueable;

    /**
     * Queue the search ID and the event ID to deduplicate on (null for a v1 body).
     */
    public function __construct(
        public readonly string $searchId,
        public readonly ?string $eventId,
    ) {}

    /**
     * Fetch the search and handle it by status.
     *
     * @throws AlsoAskedException
     */
    public function handle(AlsoAskedClient $client, LoggerInterface $logger): void
    {
        $search = $client->getSearch($this->searchId);
        match ($search->status?->case) {
            SearchStatus::Success, SearchStatus::NoResults, SearchStatus::Error => $logger->info('AlsoAsked search complete', [
                'search' => $search->id,
                'event' => $this->eventId,
                'questions' => \iterator_count($search->resultsDepthFirst()),
            ]),
            // Not complete yet, deleted, or a status this SDK version doesn't know.
            default => $logger->info('AlsoAsked search not complete', ['search' => $search->id]),
        };
    }
}
