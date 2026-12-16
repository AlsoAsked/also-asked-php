<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Error\ErrorFactory;
use AlsoAsked\Api\Internal\Error\WaitFacts;
use AlsoAsked\Api\Internal\Http\MetaCopy;
use AlsoAsked\Api\Internal\Retry\Completed;
use AlsoAsked\Api\Internal\Retry\Requester;
use AlsoAsked\Api\Internal\Retry\SearchPoll;
use AlsoAsked\Api\Internal\Retry\SearchPost;
use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Internal\Time\Deadline;
use AlsoAsked\Api\Internal\Time\Deadlines;
use AlsoAsked\Api\Internal\Time\Moment;
use AlsoAsked\Api\Model\Search;

/**
 * Runs a search call from the first POST to the complete search: perform and start send it, and the wait polls it.
 *
 * @internal
 */
final readonly class SearchLifecycle
{
    public function __construct(
        private Config $config,
        private Requester $requester,
        private ResponseReader $reader,
        private ErrorFactory $errors,
        private Deadlines $deadlines,
    ) {}

    /**
     * Send the search and wait until it is complete: the body of performSearch().
     *
     * @param float|int $waitTimeout seconds for the whole call, polls included
     *
     * @throws AlsoAskedException
     */
    public function perform(
        SearchRequest $request,
        float|int $waitTimeout,
        \DateTimeInterface|float|int|null $deadline,
        CallOptions $options,
    ): Search {
        $waitSeconds = $this->deadlines->waitSeconds($waitTimeout);
        $state = SearchState::posting($request->key, $request->inputs(), $this->now(), $request->termCount() > 1);
        $bound = $this->deadlines->bound($deadline);
        $waitBound = new Deadline($this->deadlines->clock(), $waitSeconds);
        $timeout = $request->termCount() === 1 ? Defaults::REQUEST_TIMEOUT_SYNC_POST : Defaults::REQUEST_TIMEOUT_OTHER;
        $done = $this->post($request, $state, CallBounds::of($bound, $waitBound), $timeout, $options, null);
        $search = $this->reader->started($done, $request->key, $state);
        if ($search->isDeleted()) {
            throw $this->errors->deletedOnStart($search->id, $done->facts($request->key, $search->id), $done->meta);
        }
        $state->started($search, $search->meta?->replayed === true);
        if ($search->isComplete()) {
            return $search;
        }

        return $this->poll($search->id, $state, CallBounds::of($bound, $waitBound), null, $options, $this->gapsAfterPost());
    }

    /**
     * Send the search and return it as the API answered, complete or not: the body of startSearch().
     *
     * It has no wait timeout: only the deadline bounds it, and a conflict is waited out only for the start-search
     * budget.
     *
     * @throws AlsoAskedException
     */
    public function start(SearchRequest $request, \DateTimeInterface|float|int|null $deadline, CallOptions $options): Search
    {
        $state = SearchState::posting($request->key, $request->inputs(), $this->now(), true);
        $done = $this->post(
            $request,
            $state,
            CallBounds::of($this->deadlines->bound($deadline)),
            Defaults::REQUEST_TIMEOUT_OTHER,
            $options,
            new Deadline($this->deadlines->clock(), Defaults::START_SEARCH_CONFLICT_BUDGET),
        );

        return $this->reader->started($done, $request->key, $state);
    }

    /**
     * Wait for an existing search, polling it at once.
     *
     * The wait timeout doesn't cap the first GET: its time to headers is the request timeout cut at the deadline, and
     * it reads the whole body, so a wait timeout of 0 still reads the search once.
     *
     * @param float|int $waitTimeout seconds for the whole call
     *
     * @throws AlsoAskedException
     */
    public function waitFor(
        string $searchId,
        float|int $waitTimeout,
        \DateTimeInterface|float|int|null $deadline,
        CallOptions $options,
    ): Search {
        $waitSeconds = $this->deadlines->waitSeconds($waitTimeout);
        $state = SearchState::waiting($this->now());
        $bound = $this->deadlines->bound($deadline);
        $bounds = CallBounds::of($bound, new Deadline($this->deadlines->clock(), $waitSeconds));

        return $this->poll($searchId, $state, $bounds, CallBounds::of($bound), $options, $this->gapsFromNow());
    }

    /**
     * The date of the clock's present moment.
     */
    private function now(): \DateTimeImmutable
    {
        return Moment::at($this->deadlines->clock()->now());
    }

    /**
     * Send the `POST /search` of a request and keep what it left in the state.
     *
     * @param float $timeout the request timeout when the client sets none
     *
     * @throws AlsoAskedException
     */
    private function post(
        SearchRequest $request,
        SearchState $state,
        CallBounds $bounds,
        float $timeout,
        CallOptions $options,
        ?Deadline $conflictBound,
    ): Completed {
        $call = new SearchPost(
            $options->limits($this->config, $timeout),
            $bounds,
            $request->body(),
            $state,
            $conflictBound,
        );
        $done = $this->requester->execute($call);
        $state->record($done);

        return $done;
    }

    /**
     * Poll a search, a gap apart, until it is complete.
     *
     * @param CallBounds $bounds the deadline and the wait timeout
     * @param null|CallBounds $first the bounds of the first poll's first attempt, when they aren't `$bounds`
     * @param \Generator<int, float> $gaps seconds to sleep before each poll
     *
     * @throws AlsoAskedException
     */
    private function poll(
        string $searchId,
        SearchState $state,
        CallBounds $bounds,
        ?CallBounds $first,
        CallOptions $options,
        \Generator $gaps,
    ): Search {
        while (true) {
            $gap = $gaps->current();
            $this->deadlines->clock()->sleep($bounds->cut($gap));
            $gaps->next();
            if ($gap > 0.0 && $bounds->expired()) {
                throw $this->errors->waitTimeout(
                    $searchId,
                    new WaitFacts(
                        $state->idempotencyKey(),
                        $state->lastSearch(),
                        $state->lastIdentity(),
                        $state->lastMeta(),
                        null,
                        0,
                    ),
                );
            }
            $search = $this->pollOnce($searchId, $state, $bounds, $first, $options);
            if ($search !== null) {
                return $search;
            }
            $first = null;
        }
    }

    /**
     * One poll, and the complete search it found, or null while the search is still running.
     *
     * @param null|CallBounds $first the bounds of the first attempt, when they aren't `$bounds`
     *
     * @throws AlsoAskedException
     */
    private function pollOnce(
        string $searchId,
        SearchState $state,
        CallBounds $bounds,
        ?CallBounds $first,
        CallOptions $options,
    ): ?Search {
        $remaining = ($first ?? $bounds)->remaining();
        $call = new SearchPoll(
            $searchId,
            $options->limits($this->config)->cappedAt($remaining !== null && $remaining <= 0.0 ? null : $remaining),
            $bounds,
            $state,
            $first,
        );
        $done = $this->requester->execute($call);
        $state->record($done);

        return $this->polled($done, $searchId, $state);
    }

    /**
     * The complete search that a poll found, with the call's key; null while the search is still running.
     *
     * @throws AlsoAskedException
     */
    private function polled(Completed $done, string $searchId, SearchState $state): ?Search
    {
        $search = $this->reader->search($done, $searchId);
        $key = $state->idempotencyKey();
        if ($key === null) {
            $meta = $done->meta;
        } else {
            $meta = MetaCopy::withKey($done->meta, $key, $state->replayed());
            $search = $search->withMeta($meta);
        }
        $state->polled($search, $meta);
        if ($search->isDeleted()) {
            throw $this->errors->deletedWhileWaiting($search->id, $done->facts($key, $search->id), $meta);
        }

        return $search->isComplete() ? $search : null;
    }

    /**
     * The gaps before the polls that follow a POST: five, ten, 20 and 40 seconds, then one minute for ever.
     *
     * @return \Generator<int, float>
     */
    private function gapsAfterPost(): \Generator
    {
        yield from Defaults::POLL_GAPS;

        while (true) {
            yield Defaults::POLL_INTERVAL;
        }
    }

    /**
     * The gaps before the polls of a search that is waited for from the start.
     *
     * There is no gap before the first poll, then those that follow a POST.
     *
     * @return \Generator<int, float>
     */
    private function gapsFromNow(): \Generator
    {
        yield 0.0;

        yield from $this->gapsAfterPost();
    }
}
