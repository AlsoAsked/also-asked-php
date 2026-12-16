<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Operation;

use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Defaults;
use AlsoAsked\Api\Internal\Retry\Limits;

/**
 * The per-call overrides of the client's request timeout and retry options, checked when the call is made.
 *
 * @internal
 */
final readonly class CallOptions
{
    private function __construct(
        private ?float $requestTimeout,
        private ?int $maxRetries,
        private ?float $maxRetryWait,
    ) {}

    /**
     * Check the per-call overrides and keep them.
     *
     * @throws InvalidArgumentException
     */
    public static function create(
        float|int|null $requestTimeout,
        ?int $maxRetries,
        float|int|null $maxRetryWait,
    ): self {
        if ($requestTimeout !== null && (!\is_finite((float) $requestTimeout) || $requestTimeout <= 0)) {
            throw new InvalidArgumentException(
                'requestTimeout must be a finite number of seconds, greater than zero.',
                'requestTimeout',
            );
        }
        if ($maxRetries !== null && $maxRetries < 0) {
            throw new InvalidArgumentException('maxRetries must be a non-negative integer.', 'maxRetries');
        }
        if ($maxRetryWait !== null && (!\is_finite((float) $maxRetryWait) || $maxRetryWait < 0)) {
            throw new InvalidArgumentException(
                'maxRetryWait must be a finite number of seconds, at least zero.',
                'maxRetryWait',
            );
        }

        return new self(
            $requestTimeout === null ? null : (float) $requestTimeout,
            $maxRetries,
            $maxRetryWait === null ? null : (float) $maxRetryWait,
        );
    }

    /**
     * The limits of one request of the call, with the client's options as the defaults.
     */
    public function limits(Config $config, float $defaultTimeout = Defaults::REQUEST_TIMEOUT_OTHER): Limits
    {
        return new Limits(
            $this->requestTimeout ?? $config->requestTimeout ?? $defaultTimeout,
            $this->requestTimeout === null && $config->requestTimeout === null,
            $this->maxRetries ?? $config->maxRetries,
            $this->maxRetryWait ?? $config->maxRetryWait,
        );
    }
}
