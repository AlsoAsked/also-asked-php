<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Time\CallBounds;

/**
 * A read: `GET` of a path, such as the account, a search or a page of the history.
 *
 * @internal
 */
final readonly class GetCall extends BaseCall
{
    /**
     * A read of a path.
     *
     * @param string $path names the request in messages
     * @param string $target the path with its query, which the URL is built from
     * @param null|int $resumePage the history page a rate-limit error of the call carries, for iterateSearches() to
     *                             resume from
     */
    public function __construct(
        string $path,
        string $target,
        Limits $limits,
        CallBounds $bounds,
        private ?int $resumePage = null,
    ) {
        parent::__construct('GET', $path, $target, $limits, $bounds);
    }

    #[\Override]
    public function resumePage(): ?int
    {
        return $this->resumePage;
    }
}
