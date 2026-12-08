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
        private SearchFlow $flow,
        private ErrorFactory $errors,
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
        $call = Call::get(
            '/search',
            '/search'.($query === [] ? '' : '?'.\implode('&', $query)),
            Limits::from($this->config, Defaults::REQUEST_TIMEOUT_OTHER),
            new Deadline($this->seams->clock, $deadline),
        );
        [$response, $meta] = $this->requester->execute($call);

        return $this->flow->page($response, $meta, $call);
    }

    /**
     * @return \Generator<int, SearchSummary>
     *
     * @throws AlsoAskedException
     * @throws RateLimitException
     */
    public function walk(int $page, int $count, ?float $deadline): \Generator
    {
        $seen = [];
        $bound = new Deadline($this->seams->clock, $deadline);
        for ($current = $page;; ++$current) {
            try {
                $result = $this->page($current, $count, $bound->remaining());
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
