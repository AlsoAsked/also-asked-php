<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * The time and retry limits of one call.
 *
 * @internal
 */
final readonly class Limits
{
    public function __construct(
        public float $requestTimeout,
        public bool $timeoutIsDefault,
        public int $maxRetries,
        public float $maxRetryWait,
    ) {}

    /**
     * The configured limits, with `$defaultTimeout` as the request timeout when none is configured.
     */
    public static function from(Config $config, float $defaultTimeout = Defaults::REQUEST_TIMEOUT_OTHER): self
    {
        return new self(
            $config->requestTimeout ?? $defaultTimeout,
            $config->requestTimeout === null,
            $config->maxRetries,
            $config->maxRetryWait,
        );
    }

    /**
     * The same limits with the request timeout cut to `$seconds`.
     */
    public function cappedAt(?float $seconds): self
    {
        if ($seconds === null) {
            return $this;
        }

        return new self(\min($this->requestTimeout, $seconds), $this->timeoutIsDefault, $this->maxRetries, $this->maxRetryWait);
    }
}
