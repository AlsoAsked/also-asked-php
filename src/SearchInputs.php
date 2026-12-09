<?php

declare(strict_types=1);

namespace AlsoAsked\Api;

/**
 * The terms and options a performSearch() or startSearch() call sent, never its headers.
 *
 * SearchOutcomeUnknownException carries them for the safe resend: the same terms in the same order and the same
 * options, with the exception's idempotencyKey.
 */
final readonly class SearchInputs
{
    /**
     * @internal
     *
     * @param list<string> $terms
     */
    public function __construct(
        /**
         * The terms as sent, in order.
         *
         * @var list<string>
         */
        public array $terms,
        /** The search options as the call passed them, without the idempotency key, or null when it passed none. */
        public ?SearchOptions $options,
    ) {}
}
