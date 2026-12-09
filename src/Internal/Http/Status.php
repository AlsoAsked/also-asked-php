<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Http;

/**
 * What an HTTP status means to the SDK, which both the retry policy and the error classifier ask.
 *
 * @internal
 */
final class Status
{
    private function __construct() {}

    /**
     * Whether a status is 2xx.
     */
    public static function isSuccess(int $status): bool
    {
        return $status >= 200 && $status < 300;
    }

    /**
     * Whether a status is 3xx; the SDK never follows a redirect.
     */
    public static function isRedirect(int $status): bool
    {
        return $status >= 300 && $status < 400;
    }

    /**
     * Whether a 5xx may pass on a retry.
     *
     * Any 5xx may but 525 and 526, which Cloudflare sends when its TLS connection to the origin fails.
     */
    public static function isTransientServerError(int $status): bool
    {
        return $status >= 500 && $status !== 525 && $status !== 526;
    }
}
