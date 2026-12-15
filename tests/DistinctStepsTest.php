<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\Runner;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The `distinctSteps` expectation: each listed step returned a value and all those values differ.
 *
 * @internal
 */
#[CoversNothing]
final class DistinctStepsTest extends TestCase
{
    public function testEqualValuesFail(): void
    {
        $failures = $this->failures(['s1', 's2'], [
            's1' => '2b5d3c1e-8f4a-4c6b-9d2e-1a3f5b7c9d0e',
            's2' => '2b5d3c1e-8f4a-4c6b-9d2e-1a3f5b7c9d0e',
        ]);

        self::assertNotSame([], $failures);
        self::assertStringContainsString('returned the same value', $failures[0] ?? '');
    }

    public function testDistinctValuesPass(): void
    {
        self::assertSame([], $this->failures(['s1', 's2'], [
            's1' => '2b5d3c1e-8f4a-4c6b-9d2e-1a3f5b7c9d0e',
            's2' => '6e8f0a2b-4c6d-4e8f-a0b2-c4d6e8f0a2b4',
        ]));
    }

    public function testAListedStepWithoutAValueFails(): void
    {
        $steps = [
            's1' => '2b5d3c1e-8f4a-4c6b-9d2e-1a3f5b7c9d0e',
            's2' => new \RuntimeException('no value'),
            's3' => null,
        ];

        self::assertNotSame([], $this->failures(['missing'], $steps));
        self::assertNotSame([], $this->failures(['s2'], $steps));
        self::assertNotSame([], $this->failures(['s3'], $steps));
    }

    public function testDistinctStepsIsAKnownExpectationKey(): void
    {
        $failures = (new \ReflectionMethod(Runner::class, 'unknownExpectations'))->invoke(null, [
            'distinctSteps' => ['s1', 's2'],
            'steps' => [],
        ]);

        self::assertSame([], $failures);
    }

    /**
     * @param list<string> $stepIds
     * @param array<string, mixed> $steps
     *
     * @return list<string>
     */
    private function failures(array $stepIds, array $steps): array
    {
        $result = (new \ReflectionMethod(Runner::class, 'distinctStepFailures'))->invoke(null, $stepIds, $steps);
        self::assertIsArray($result);

        return \array_values(\array_map(static fn (mixed $failure): string => \is_scalar($failure) ? (string) $failure : '', $result));
    }
}
