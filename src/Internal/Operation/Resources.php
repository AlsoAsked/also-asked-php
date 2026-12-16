<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Retry\DeleteCall;
use AlsoAsked\Api\Internal\Retry\GetCall;
use AlsoAsked\Api\Internal\Retry\Requester;
use AlsoAsked\Api\Internal\Time\CallBounds;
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
     * Get the account the API key belongs to.
     *
     * @throws AlsoAskedException
     */
    public function account(\DateTimeInterface|float|int|null $deadline, CallOptions $options): Account
    {
        $call = new GetCall(
            '/account',
            '/account',
            $options->limits($this->config),
            CallBounds::of($this->deadlines->bound($deadline)),
        );

        return $this->reader->account($this->requester->execute($call));
    }

    /**
     * Get one search by its ID.
     *
     * @throws AlsoAskedException
     */
    public function search(string $searchId, \DateTimeInterface|float|int|null $deadline, CallOptions $options): Search
    {
        $call = new GetCall(
            "/search/{$searchId}",
            "/search/{$searchId}",
            $options->limits($this->config),
            CallBounds::of($this->deadlines->bound($deadline)),
        );

        return $this->reader->search($this->requester->execute($call));
    }

    /**
     * Delete a search, and return the metadata of the response.
     *
     * @throws AlsoAskedException
     */
    public function delete(string $searchId, \DateTimeInterface|float|int|null $deadline, CallOptions $options): ResponseMeta
    {
        $call = new DeleteCall(
            $searchId,
            $options->limits($this->config),
            CallBounds::of($this->deadlines->bound($deadline)),
        );

        return $this->requester->execute($call)->meta;
    }
}
