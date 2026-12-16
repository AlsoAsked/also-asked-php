<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Internal\Time\Deadline;

/**
 * One logical request, as the requester sends it through the retry policy.
 *
 * It says where the request goes, what bounds it, and the few ways its kind differs from the others.
 *
 * @internal
 */
interface Call
{
    /**
     * The HTTP method.
     */
    public function method(): string;

    /**
     * The path after the base URL, without the query; it names the request in messages.
     */
    public function path(): string;

    /**
     * The path with its query, which the URL is built from.
     */
    public function target(): string;

    /**
     * The time and retry limits of the call.
     */
    public function limits(): Limits;

    /**
     * The deadline and wait timeout that bound the call.
     */
    public function bounds(): CallBounds;

    /**
     * The bounds of the first attempt's time to headers and body read, which only the first GET of a wait loosens.
     */
    public function firstAttemptBounds(): CallBounds;

    /**
     * The idempotency key the call carries, or null when it has none.
     */
    public function idempotencyKey(): ?string;

    /**
     * What the call knows of the search it belongs to, or null when it belongs to none.
     */
    public function search(): ?SearchLedger;

    /**
     * The search the call polls, or null when it polls none.
     */
    public function searchId(): ?string;

    /**
     * The history page that a rate-limit error of the call carries, or null.
     */
    public function resumePage(): ?int;

    /**
     * Whether an attempt of the call may create a search, so that a lost response leaves its outcome unknown.
     */
    public function createsSearch(): bool;

    /**
     * Whether a 429 is waited out however long the API asks, because the call is a poll of a search it already has.
     */
    public function waitsOutRateLimit(): bool;

    /**
     * Whether the call polls the search that `performSearch()` created, so that its errors say to wait for it again.
     */
    public function searchKnown(): bool;

    /**
     * The bound after which the call stops waiting for another request to release its key, or null when it has none.
     */
    public function conflictBound(): ?Deadline;

    /**
     * What to send in an attempt that has `$timeout` seconds, given what the earlier attempts left.
     *
     * @return array{json: null|string, headers: array<string, string>, timeout: float} the JSON body, its headers and
     *                                                                                  the time to the headers
     */
    public function payload(float $timeout, AttemptLog $log): array;

    /**
     * The call that tells whether a 404 on this one only means that an earlier attempt succeeded.
     *
     * It is null for a call that has no such question.
     *
     * @param float $timeout seconds the confirming request may take
     */
    public function confirmation(float $timeout): ?self;
}
