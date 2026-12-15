<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * The idempotency-key seam of a scenario: its listed keys, in order, or no replacement maker when it lists none, so
 * the SDK's own generator makes the keys.
 */
final class KeySeam
{
    private int $asked = 0;

    /**
     * @param null|list<string> $values
     */
    public function __construct(private readonly ?array $values) {}

    /**
     * The replacement key maker, or null when the scenario lists no keys and the SDK's generator makes them.
     *
     * @return null|\Closure(): string
     */
    public function maker(): ?\Closure
    {
        if ($this->values === null) {
            return null;
        }

        return function (): string {
            ++$this->asked;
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
