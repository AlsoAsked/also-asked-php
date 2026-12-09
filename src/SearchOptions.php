<?php

declare(strict_types=1);

namespace AlsoAsked\Api;

use AlsoAsked\Api\Enum\Language;
use AlsoAsked\Api\Enum\Region;
use AlsoAsked\Api\Model\Coordinates;

/**
 * The search inputs of performSearch() and startSearch() other than the terms.
 *
 * Leave an input out to use the API's default; the SDK never sends an input you didn't set.
 */
final readonly class SearchOptions
{
    /**
     * Create search options with named arguments, for example `new SearchOptions(depth: 3)`.
     */
    public function __construct(
        /** The language of the search; the API's default is `en`. Use the Language cases: codes are case-sensitive. */
        public Language|string|null $language = null,
        /** The region of the search; the API's default is `us`. Use the Region cases: codes are case-sensitive. */
        public Region|string|null $region = null,
        /**
         * How many levels of child results to fetch, 1 to 3; the API's default is 2.
         *
         * Depth 1 or 2 costs one credit per unique term without stored results, and depth 3 costs four.
         */
        public ?int $depth = null,
        /**
         * Whether to fetch new results even when stored results exist; the API's default is false.
         *
         * True charges every term. On the sandbox every term costs sandbox credits either way.
         */
        public ?bool $fresh = null,
        /** Whether to send webhook events for the search; the API's default is true. */
        public ?bool $notifyWebhooks = null,
        /** The point to search from; both values must be finite. Left out, the search is sent without coordinates. */
        public ?Coordinates $coordinates = null,
        /**
         * The idempotency key of the search.
         *
         * Pass a stored key for your own retries, a queue redelivery or a cron re-run, and keep the same terms in the
         * same order when you resend, because the API compares them in order. A key reused for a different search gets
         * IdempotencyKeyMismatchException. Without one, the SDK generates a key for the call. 1 to 255 visible ASCII
         * characters, without space, `"`, `,` or `\`.
         */
        public ?string $idempotencyKey = null,
    ) {}
}
