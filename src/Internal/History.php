<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Model\SearchPage;
use AlsoAsked\Api\Model\SearchSummary;

/**
 * Reads the search history: one page, or the walk over all of it.
 *
 * @internal
 */
final readonly class History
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
     * @throws AlsoAskedException
     */
    public function page(?int $page, ?int $count, ?float $deadline): SearchPage
    {
        $query = [];
        if ($page !== null) {
            $query[] = "page={$page}";
        }
        if ($count !== null) {
            $query[] = "count={$count}";
        }
        $call = CallSpec::get(
            '/search',
            '/search'.($query === [] ? '' : '?'.\implode('&', $query)),
            Limits::from($this->config, Defaults::REQUEST_TIMEOUT_OTHER),
            new Deadline($this->seams->clock, $deadline),
        );

        return $this->reader->page($this->requester->execute($call));
    }

    /**
     * Walk the history, page by page. A number of seconds bounds each page request; a point in time bounds them all.
     *
     * @return \Generator<int, SearchSummary>
     *
     * @throws AlsoAskedException
     * @throws RateLimitException
     */
    public function walk(int $page, int $count, \DateTimeInterface|float|int|null $deadline): \Generator
    {
        $seen = [];
        for ($current = $page;; ++$current) {
            try {
                $result = $this->page($current, $count, $this->deadlines->seconds($deadline));
            } catch (RateLimitException $error) {
                throw $error->page === null ? $this->errors->withPage($error, $current) : $error;
            }
            foreach ($result->results as $item) {
                if (!isset($seen[$item->id])) {
                    $seen[$item->id] = true;

                    yield $item;
                }
            }
            if ($result->results === [] || \count($result->results) < $count) {
                return;
            }
        }
    }
}
