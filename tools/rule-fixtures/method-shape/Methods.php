<?php

// expect: AlsoAsked\Api\Internal\RuleFixture\TooManyParameters::many() takes 6 parameters
// expect: AlsoAsked\Api\Internal\RuleFixture\FlagMethods::branch() takes the boolean flag $fast
// expect: AlsoAsked\Api\Internal\RuleFixture\FlagMethods::ternary() takes the boolean flag $fast
// expect: AlsoAsked\Api\Internal\RuleFixture\FlagMethods::__construct() takes the boolean flag $fast

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\RuleFixture;

final class TooManyParameters
{
    public function five(int $a, int $b, int $c, int $d, int $e): int
    {
        return $a + $b + $c + $d + $e;
    }

    public function many(int $a, int $b, int $c, int $d, int $e, int $f): int
    {
        return $a + $b + $c + $d + $e + $f;
    }
}

final class FlagMethods
{
    private int $speed = 0;

    public function __construct(bool $fast)
    {
        if ($fast) {
            $this->speed = 2;
        }
    }

    public function branch(bool $fast): int
    {
        if ($fast) {
            return 1;
        }

        return $this->speed;
    }

    public function ternary(bool $fast): int
    {
        return $fast ? 1 : 0;
    }

    public function passedOn(bool $fast): int
    {
        return $this->branchless($fast);
    }

    private function branchless(bool $value): int
    {
        return (int) $value;
    }
}
