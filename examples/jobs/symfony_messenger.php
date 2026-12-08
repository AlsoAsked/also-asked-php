<?php

declare(strict_types=1);

namespace Examples\Jobs;

// snippet:start queue_job_symfony op.performSearch helper.newIdempotencyKey
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\SearchOptions;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Carries the idempotency key, created when the message is dispatched.
 */
final readonly class RunSearchMessage
{
    /**
     * @param list<string> $terms
     */
    public function __construct(
        public array $terms,
        public string $key,
    ) {}
}

#[AsMessageHandler]
final readonly class RunSearchHandler
{
    public function __construct(
        private AlsoAskedClient $client,
        private LoggerInterface $logger,
    ) {}

    /**
     * Run the search; an exception, including an unknown outcome, makes Messenger retry the message with the same key.
     *
     * @throws AlsoAskedException
     */
    public function __invoke(RunSearchMessage $message): void
    {
        $search = $this->client->performSearch($message->terms, new SearchOptions(idempotencyKey: $message->key));
        $this->logger->info("{$search->id}: {$search->status?->value}");
    }
}
// snippet:end
