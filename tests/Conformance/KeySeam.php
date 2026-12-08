<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * The idempotency-key seam of a scenario: its listed keys, in order, or real UUIDs when it lists none.
 */
final class KeySeam
{
    private int $asked = 0;

    /**
     * @param null|list<string> $values
     */
    public function __construct(private readonly ?array $values) {}

    /**
     * @return \Closure(): string
     */
    public function maker(): \Closure
    {
        return function (): string {
            ++$this->asked;
            if ($this->values === null) {
                $bytes = \random_bytes(16);
                $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x40);
                $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80);
                $hex = \bin2hex($bytes);

                return \substr($hex, 0, 8).'-'.\substr($hex, 8, 4).'-'.\substr($hex, 12, 4).'-'.\substr($hex, 16, 4).'-'.\substr($hex, 20);
            }
            if ($this->asked > \count($this->values)) {
                return \sprintf('overflow-key-%04d', $this->asked);
            }

            return $this->values[$this->asked - 1];
        };
    }

    /**
     * @return list<string>
     */
    public function failures(): array
    {
        if ($this->values !== null && $this->asked > \count($this->values)) {
            return ["the SDK asked for {$this->asked} keys, but the scenario lists ".\count($this->values)];
        }

        return [];
    }
}
