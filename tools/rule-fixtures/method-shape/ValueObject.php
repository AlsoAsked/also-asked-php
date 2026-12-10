<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\RuleFixture;

final readonly class ValueObject
{
    public function __construct(
        public int $a,
        public int $b,
        public int $c,
        public int $d,
        public int $e,
        public int $f,
        public bool $flag,
    ) {}
}
