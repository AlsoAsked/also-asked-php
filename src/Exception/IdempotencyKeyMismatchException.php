<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The idempotency key was already used for a search with other terms or options (`idempotency_key_mismatch`).
 *
 * Use a new key for a new search, and resend with the same terms in the same order to get the existing one.
 */
final class IdempotencyKeyMismatchException extends ApiException {}
