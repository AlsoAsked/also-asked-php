<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Exception;

/**
 * The client can't be set up.
 *
 * The cause is an empty or malformed API key, an unknown key prefix without a base URL, an environment that doesn't
 * match the key, a blank webhook signing key, or an option the HTTP client can't honour.
 */
final class ConfigurationException extends AlsoAskedException
{
    /**
     * @internal
     */
    public function __construct(string $message)
    {
        parent::__construct($message, false);
    }
}
