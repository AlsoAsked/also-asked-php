<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Exception\AlsoAskedException;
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
        private SearchFlow $flow,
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
        $state = new SearchState($key, new SearchInputs($values, $options), $this->deadlines->now());
        $state->asyncFirst = !$wait || \count($values) > 1;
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
        $call = Call::post(
            Limits::from($this->config, $postDefault),
            SearchFlow::body($values, $options),
            $key,
            $state,
            $decider,
            $conflictBound,
            $waitBound,
            $bound,
        );
        [$response, $meta] = $this->requester->execute($call);
        [$search, $finished] = $this->flow->started($response, $meta, $state, $key, $wait);
        if ($finished) {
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
        $state = new SearchState('', new SearchInputs([], null), $this->deadlines->now());
        $state->searchId = $searchId;
        $clock = $this->seams->clock;

        return $this->wait($searchId, $state, $this->deadlines->bound($deadline), new Deadline($clock, (float) $waitTimeout), true);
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
            if ($waitBound->expired() || ($bound->remaining() !== null && $bound->expired())) {
                throw $this->errors->waitTimeout(
                    $searchId,
                    $state->idempotencyKey === '' ? null : $state->idempotencyKey,
                    $state->lastSearch,
                    $state->lastIdentity,
                    $state->lastMeta,
                );
            }
            $pollBound = Deadline::least([$bound, $waitBound]);
            $call = Call::poll(
                $searchId,
                Limits::from($this->config, Defaults::REQUEST_TIMEOUT_OTHER)->cappedAt($pollBound),
                $state,
                $state->idempotencyKey === '' ? null : $state->idempotencyKey,
                $waitBound,
                new Deadline($clock, $pollBound === null ? null : \max(0.0, $pollBound)),
            );
            [$response, $meta] = $this->requester->execute($call);
            $search = $this->flow->polled($response, $meta, $state, $searchId);
            if ($search !== null) {
                return $search;
            }
        }
    }
}
