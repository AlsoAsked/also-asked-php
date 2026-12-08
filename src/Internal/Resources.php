<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;

/**
 * The single-resource calls: the account, one search and the deletion of a search.
 *
 * @internal
 */
final readonly class Resources
{
    public function __construct(
        private Config $config,
        private Requester $requester,
        private SearchFlow $flow,
        private Deadlines $deadlines,
    ) {}

    /**
     * @throws AlsoAskedException
     */
    public function account(\DateTimeInterface|float|int|null $deadline): Account
    {
        $call = Call::get('/account', '/account', Limits::from($this->config), $this->deadlines->bound($deadline));
        [$response, $meta] = $this->requester->execute($call);

        return $this->flow->account($response, $meta, $call);
    }

    /**
     * @throws AlsoAskedException
     */
    public function search(string $searchId, \DateTimeInterface|float|int|null $deadline): Search
    {
        $call = Call::get("/search/{$searchId}", "/search/{$searchId}", Limits::from($this->config), $this->deadlines->bound($deadline));
        [$response, $meta] = $this->requester->execute($call);

        return $this->flow->search($response, $meta, $call);
    }

    /**
     * @throws AlsoAskedException
     */
    public function delete(string $searchId, \DateTimeInterface|float|int|null $deadline): ResponseMeta
    {
        $call = Call::delete($searchId, Limits::from($this->config), $this->deadlines->bound($deadline));
        [, $meta] = $this->requester->execute($call);

        return $meta;
    }
}
