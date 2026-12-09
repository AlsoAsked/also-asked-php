<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal;

use AlsoAsked\Api\Internal\Time\Clock;
use AlsoAsked\Api\Internal\Time\SystemClock;

/**
 * The internal seams of a client: clock, randomness, key generation and the body inactivity limit.
 *
 * @internal
 */
final readonly class Seams
{
    /**
     * @param null|\Closure():float $random a value in [0, 1) for jitter, or null for the system's random numbers
     * @param null|\Closure():string $keyMaker makes an idempotency key, or null for a random version 4 UUID
     * @param float $bodyInactivityLimit seconds a response body may go without a byte
     */
    public function __construct(
        public Clock $clock = new SystemClock(),
        public ?\Closure $random = null,
        public ?\Closure $keyMaker = null,
        public float $bodyInactivityLimit = Defaults::BODY_INACTIVITY_LIMIT,
    ) {}

    /**
     * A value in [0, 1).
     */
    public function draw(): float
    {
        if ($this->random !== null) {
            return ($this->random)();
        }

        return \random_int(0, 999_999) / 1_000_000;
    }

    /**
     * A new version 4 UUID from the operating system's random source, or the key seam's value.
     */
    public function newKey(): string
    {
        if ($this->keyMaker !== null) {
            return ($this->keyMaker)();
        }
        $bytes = \random_bytes(16);
        $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80);

        return \vsprintf('%s%s-%s-%s-%s-%s%s%s', \str_split(\bin2hex($bytes), 4));
    }
}
