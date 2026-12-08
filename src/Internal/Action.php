<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

/**
 * What to do with one response: send again after a delay, raise its error, or accept it.
 *
 * @internal
 */
final readonly class Action
{
    public const DONE = 'done';
    public const RAISE = 'raise';
    public const RETRY = 'retry';

    private function __construct(
        public string $kind,
        public float $delay = 0.0,
        public bool $ambiguous = false,
        public bool $conflict = false,
        public bool $rateLimited = false,
    ) {}

    public static function done(): self
    {
        return new self(self::DONE);
    }

    public static function raise(): self
    {
        return new self(self::RAISE);
    }

    public static function retry(float $delay, bool $ambiguous = false, bool $conflict = false, bool $rateLimited = false): self
    {
        return new self(self::RETRY, $delay, $ambiguous, $conflict, $rateLimited);
    }
}
