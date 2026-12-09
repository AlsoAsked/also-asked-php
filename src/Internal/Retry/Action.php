<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\Retry;

/**
 * What to do with one response: send again after a delay, raise its error, or accept it.
 *
 * @internal
 */
final readonly class Action
{
    private function __construct(
        public ActionKind $kind,
        public float $delay = 0.0,
        public bool $ambiguous = false,
        public bool $conflict = false,
        public bool $rateLimited = false,
    ) {}

    public static function done(): self
    {
        return new self(ActionKind::Done);
    }

    public static function raise(): self
    {
        return new self(ActionKind::Raise);
    }

    public static function retry(float $delay, bool $ambiguous = false, bool $conflict = false, bool $rateLimited = false): self
    {
        return new self(ActionKind::Retry, $delay, $ambiguous, $conflict, $rateLimited);
    }
}
