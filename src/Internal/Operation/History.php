<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Retry\GetCall;
use AlsoAsked\Api\Internal\Retry\Limits;
use AlsoAsked\Api\Internal\Retry\Requester;
use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Internal\Time\Deadlines;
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
        private Requester $requester,
        private ResponseReader $reader,
        private Deadlines $deadlines,
    ) {}

    /**
     * One page of the history.
     *
     * @param null|int $page the page to read, or null for the API's default
     * @param null|int $count the searches per page, or null for the API's default
     * @param null|int $resumePage the page a rate-limit error of the call carries, for iterateSearches() to resume from
     *
     * @throws AlsoAskedException
     */
    public function page(
        ?int $page,
        ?int $count,
        \DateTimeInterface|float|int|null $deadline,
        ?int $resumePage = null,
    ): SearchPage {
        $query = [];
        if ($page !== null) {
            $query[] = "page={$page}";
        }
        if ($count !== null) {
            $query[] = "count={$count}";
        }
        $call = new GetCall(
            '/search',
            '/search'.($query === [] ? '' : '?'.\implode('&', $query)),
            Limits::from($this->config),
            CallBounds::of($this->deadlines->bound($deadline)),
            $resumePage,
        );

        return $this->reader->page($this->requester->execute($call));
    }

    /**
     * Walk the history, page by page.
     *
     * A number of seconds bounds each page request; a point in time bounds them all. A RateLimitException carries the
     * page to resume from. The deadline is checked now, not at the first step.
     *
     * @param \Closure(): void $ensureOpen refuses a page when the client has been closed
     *
     * @return \Generator<int, SearchSummary>
     *
     * @throws AlsoAskedException
     */
    public function walk(
        int $page,
        int $count,
        \DateTimeInterface|float|int|null $deadline,
        \Closure $ensureOpen,
    ): \Generator {
        $this->deadlines->seconds($deadline);

        return $this->pages($page, $count, $deadline, $ensureOpen);
    }

    /**
     * The searches of every page from `$page` on, each once, until a page comes back short.
     *
     * @param \Closure(): void $ensureOpen refuses a page when the client has been closed
     *
     * @return \Generator<int, SearchSummary>
     *
     * @throws AlsoAskedException
     */
    private function pages(
        int $page,
        int $count,
        \DateTimeInterface|float|int|null $deadline,
        \Closure $ensureOpen,
    ): \Generator {
        $seen = [];
        for ($current = $page;; ++$current) {
            $ensureOpen();
            $result = $this->page($current, $count, $deadline, $current);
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
