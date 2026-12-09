<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Error\ErrorFactory;
use AlsoAsked\Api\Internal\Retry\CallSpec;
use AlsoAsked\Api\Internal\Retry\Completed;
use AlsoAsked\Api\Internal\Retry\Limits;
use AlsoAsked\Api\Internal\Retry\Requester;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Time\Deadline;
use AlsoAsked\Api\Internal\Time\Deadlines;
use AlsoAsked\Api\Internal\Time\Moment;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\SearchInputs;
use AlsoAsked\Api\SearchOptions;

/**
 * Runs a search call from the first POST to the complete search: perform, start and the wait that follows.
 *
 * @internal
 */
final readonly class SearchLifecycle
{
    public function __construct(
        private Config $config,
        private Seams $seams,
        private Requester $requester,
        private ResponseReader $reader,
        private ErrorFactory $errors,
        private Deadlines $deadlines,
    ) {}

    /**
     * @param list<string>|string $terms
     *
     * @throws AlsoAskedException
     */
    public function run(
        array|string $terms,
        ?SearchOptions $options,
        float|int $waitTimeout,
        \DateTimeInterface|float|int|null $deadline,
        bool $wait,
    ): Search {
        $values = Config::terms($terms);
        $key = Config::idempotencyKey($options->idempotencyKey ?? $this->seams->newKey());
        Config::coordinates($options?->coordinates);
        Config::textOptions($options);
        $state = SearchState::posting($key, new SearchInputs($values, self::withoutKey($options)), Moment::at($this->seams->clock->now()), !$wait || \count($values) > 1);
        $clock = $this->seams->clock;
        $bound = $this->deadlines->bound($deadline);
        $waitBound = new Deadline($clock, (float) $waitTimeout);
        $conflictBound = $wait ? null : new Deadline($clock, Defaults::START_SEARCH_CONFLICT_BUDGET);
        $threshold = Defaults::SERVER_SYNCHRONOUS_WAIT + Defaults::ASYNC_FIRST_MARGIN;
        $decider = static function (float $effective) use ($waitBound, $bound, $threshold): bool {
            foreach ([$effective, $waitBound->remaining(), $bound->remaining()] as $seconds) {
                if ($seconds !== null && $seconds < $threshold) {
                    return true;
                }
            }

            return false;
        };
        $postDefault = $wait && \count($values) === 1 ? Defaults::REQUEST_TIMEOUT_SYNC_POST : Defaults::REQUEST_TIMEOUT_OTHER;
        $call = CallSpec::post(
            Limits::from($this->config, $postDefault),
            SearchBody::from($values, $options),
            $state->context(),
            $decider,
            $conflictBound,
            $waitBound,
            $bound,
        );
        $done = $this->requester->execute($call);
        $state->record($done);
        $search = $this->reader->started($done, $key);
        if ($search->isDeleted()) {
            if (!$wait) {
                return $search;
            }

            throw $this->errors->deleted($search->id, $key, $done->identity, $done->meta, false, $done->attempts);
        }
        $state->started($search, $search->meta?->replayed === true);
        if (!$wait || $search->isComplete()) {
            return $search;
        }

        return $this->wait($search->id, $state, $bound, $waitBound, false);
    }

    /**
     * Wait for an existing search, polling it at once.
     *
     * @throws AlsoAskedException
     */
    public function waitFor(string $searchId, float|int $waitTimeout, \DateTimeInterface|float|int|null $deadline): Search
    {
        $state = SearchState::waiting(Moment::at($this->seams->clock->now()));
        $clock = $this->seams->clock;

        return $this->wait($searchId, $state, $this->deadlines->bound($deadline), new Deadline($clock, (float) $waitTimeout), true);
    }

    /**
     * The options of a call without its idempotency key: the exception carries the key on its own.
     */
    private static function withoutKey(?SearchOptions $options): ?SearchOptions
    {
        return $options === null ? null : new SearchOptions(
            $options->language,
            $options->region,
            $options->depth,
            $options->fresh,
            $options->notifyWebhooks,
            $options->coordinates,
        );
    }

    /**
     * @throws AlsoAskedException
     */
    private function wait(string $searchId, SearchState $state, Deadline $bound, Deadline $waitBound, bool $immediate): Search
    {
        $clock = $this->seams->clock;
        $pollIndex = 0;
        while (true) {
            if ($immediate) {
                $gap = 0.0;
                $immediate = false;
            } else {
                $gap = Defaults::POLL_GAPS[$pollIndex] ?? Defaults::POLL_INTERVAL;
                ++$pollIndex;
            }
            $remaining = Deadline::least([$bound, $waitBound]);
            $clock->sleep($remaining === null ? $gap : \min($gap, $remaining));
            if ($waitBound->expired() || $bound->expired()) {
                throw $this->errors->waitTimeout(
                    $searchId,
                    $state->idempotencyKey,
                    $state->lastSearch(),
                    $state->lastIdentity(),
                    $state->lastMeta(),
                );
            }
            $pollBound = Deadline::least([$bound, $waitBound]);
            $call = CallSpec::poll(
                $searchId,
                Limits::from($this->config)->cappedAt($pollBound),
                $state->context(),
                $waitBound,
                new Deadline($clock, $pollBound === null ? null : \max(0.0, $pollBound)),
            );
            $done = $this->requester->execute($call);
            $state->record($done);
            $search = $this->polled($done, $state);
            if ($search !== null) {
                return $search;
            }
        }
    }

    /**
     * @return null|Search the complete search, or null while it is still running
     *
     * @throws AlsoAskedException
     */
    private function polled(Completed $done, SearchState $state): ?Search
    {
        $search = $this->reader->search($done);
        $state->polled($search, $done->meta);
        $key = $state->idempotencyKey;
        if ($search->isDeleted()) {
            throw $this->errors->deleted($search->id, $key, $done->identity, $done->meta, true, $done->attempts);
        }
        if (!$search->isComplete()) {
            return null;
        }
        if ($key === null) {
            return $search->withMeta($done->meta);
        }
        $meta = $done->meta;

        return $search->withMeta(new ResponseMeta(
            $meta->requestId,
            $meta->rayId,
            $meta->credits,
            $meta->rateLimit,
            $key,
            $state->replayed(),
        ));
    }
}
