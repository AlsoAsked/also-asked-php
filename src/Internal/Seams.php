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
     * @param null|\Closure():float $random a value in [0, 1) for jitter
     * @param null|\Closure():string $keyMaker makes an idempotency key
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
        $hex = \bin2hex($bytes);

        return \substr($hex, 0, 8).'-'.\substr($hex, 8, 4).'-'.\substr($hex, 12, 4).'-'.\substr($hex, 16, 4).'-'.\substr($hex, 20);
    }
}
