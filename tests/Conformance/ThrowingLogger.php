<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use Psr\Log\AbstractLogger;

/**
 * The `client.seams.logger: "throwing"` PSR-3 logger: every logging call throws.
 */
final class ThrowingLogger extends AbstractLogger
{
    public bool $called = false;

    /**
     * @param mixed $level
     * @param array<array-key, mixed> $context
     */
    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->called = true;

        throw new \RuntimeException('The configured logger throws.');
    }
}
