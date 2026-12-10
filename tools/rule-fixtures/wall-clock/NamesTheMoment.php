<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Internal\RuleFixture;

final class NamesTheMoment
{
    /**
     * @return list<\DateTimeInterface>
     */
    public function absolute(string $text): array
    {
        return [
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
            new \DateTimeImmutable('@0'),
            new \DateTimeImmutable($text),
            new \DateTimeImmutable(datetime: '2026-01-01'),
            new \DateTime(' 2026-01-01'),
        ];
    }
}
