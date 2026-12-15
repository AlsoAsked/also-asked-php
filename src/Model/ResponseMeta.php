<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Model;

/**
 * What the response headers of a call said.
 *
 * They hold the request ID, Ray ID, credits, rate limit and, for searches, the idempotency key.
 *
 * Each value is null when the response didn't carry it; none is ever filled with zero.
 */
final readonly class ResponseMeta
{
    /**
     * @internal
     */
    public function __construct(
        /** The response's `X-Request-Id`, to give support; an opaque string. */
        public ?string $requestId,
        /** The response's usable `CF-Ray` header, or for an error response a non-empty Cloudflare JSON `ray_id` string without a comma; give it to support when there is no request ID. */
        public ?string $rayId,
        /** The account's spendable credits after the call, from `X-AlsoAsked-Credits`. */
        public ?int $credits,
        /** The rate limit, set only when every `X-RateLimit-*` header is present. */
        public ?RateLimit $rateLimit,
        /**
         * The idempotency key the search was sent with.
         *
         * Null outside performSearch() and startSearch().
         */
        public ?string $idempotencyKey = null,
        /** Whether the API returned an existing search for the idempotency key instead of creating one. */
        public bool $replayed = false,
    ) {}
}
