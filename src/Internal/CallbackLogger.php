<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use Psr\Log\AbstractLogger;

/**
 * A PSR-3 logger that forwards each debug diagnostic to a caller's callable.
 *
 * @internal
 */
final class CallbackLogger extends AbstractLogger
{
    /**
     * @var \Closure(string): void
     */
    private readonly \Closure $callback;

    /**
     * A logger over a callable that receives the message text.
     *
     * @param callable(string): void $callback
     */
    public function __construct(callable $callback)
    {
        $this->callback = \Closure::fromCallable($callback);
    }

    /**
     * Send one diagnostic to the callable.
     *
     * @param mixed $level
     * @param array<array-key, mixed> $context
     */
    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        ($this->callback)((string) $message);
    }
}
