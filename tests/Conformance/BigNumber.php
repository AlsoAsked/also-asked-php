<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

/**
 * A JSON number token PHP would round, kept as its source text so a reply body encodes it unchanged.
 */
final readonly class BigNumber
{
    public function __construct(public string $text) {}
}
