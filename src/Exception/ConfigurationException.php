<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The client can't be set up.
 *
 * The cause is an empty, unset or malformed API key, an unknown key prefix without a base URL, an environment that
 * doesn't match the key, a base URL that isn't an https URL with a path (or http to a loopback host), a
 * requestTimeout, maxRetries, maxRetryWait or userAgentSuffix out of range, a blank webhook signing key, or no
 * usable HTTP client: none installed, or an httpClient of an unsupported type.
 */
final class ConfigurationException extends AlsoAskedException
{
    /**
     * @internal
     */
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, false, previous: $previous);
    }
}
