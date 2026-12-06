<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Enum;

/**
 * The outcome of one term of a search, for comparing with a Query's status.
 */
enum QueryStatus: string
{
    /** The term succeeded; its results list can still be empty for some older searches. */
    case Success = 'success';

    /** Google has no results for the term; its credits are refunded. */
    case NoResults = 'no_results';

    /** The term failed; its credits are refunded. */
    case Error = 'error';
}
