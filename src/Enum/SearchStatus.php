<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

/**
 * The state of a search, for comparing with a Search's status.
 */
enum SearchStatus: string
{
    /** The search isn't complete yet: it's queueing. */
    case Queueing = 'queueing';

    /** The search isn't complete yet: it's pending. */
    case Pending = 'pending';

    /** The search isn't complete yet: it's running. */
    case Running = 'running';

    /** The search isn't complete yet: it's fetching results. */
    case Fetching = 'fetching';

    /** The search is complete with the status error. */
    case Error = 'error';

    /** The search is complete with the status no_results. */
    case NoResults = 'no_results';

    /** The search is complete; its terms can still have the status no_results or error. */
    case Success = 'success';
}
