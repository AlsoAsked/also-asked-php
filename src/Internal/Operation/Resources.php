<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Retry\CallSpec;
use AlsoAsked\Api\Internal\Retry\Limits;
use AlsoAsked\Api\Internal\Retry\Requester;
use AlsoAsked\Api\Internal\Time\Deadlines;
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
        private ResponseReader $reader,
        private Deadlines $deadlines,
    ) {}

    /**
     * @throws AlsoAskedException
     */
    public function account(\DateTimeInterface|float|int|null $deadline): Account
    {
        $call = CallSpec::get('/account', '/account', Limits::from($this->config), $this->deadlines->bound($deadline));

        return $this->reader->account($this->requester->execute($call));
    }

    /**
     * @throws AlsoAskedException
     */
    public function search(string $searchId, \DateTimeInterface|float|int|null $deadline): Search
    {
        $call = CallSpec::get("/search/{$searchId}", "/search/{$searchId}", Limits::from($this->config), $this->deadlines->bound($deadline));

        return $this->reader->search($this->requester->execute($call));
    }

    /**
     * @throws AlsoAskedException
     */
    public function delete(string $searchId, \DateTimeInterface|float|int|null $deadline): ResponseMeta
    {
        $call = CallSpec::delete($searchId, Limits::from($this->config), $this->deadlines->bound($deadline));

        return $this->requester->execute($call)->meta;
    }
}
