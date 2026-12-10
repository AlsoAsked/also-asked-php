<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\RuleFixture;

/**
 * An internal type that meets the standard.
 *
 * @internal
 */
final class GoodInternal
{
    public function __construct(public readonly int $promoted) {}

    /**
     * Does one thing.
     */
    public function run(): void {}

    /**
     * Keeps a secret.
     */
    private function hidden(): void {}
}

/**
 * A public type that meets the standard.
 */
final class GoodPublic
{
    /** The answer. */
    public const ANSWER = 42;

    /** A count. */
    public int $count = 0;

    /**
     * Counts.
     */
    public function count(): int
    {
        return $this->count;
    }
}
