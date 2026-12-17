<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\Checker;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The central checker's `distinctSteps` expectation: each listed step returned a value and all those values differ.
 *
 * @internal
 */
#[CoversNothing]
final class DistinctStepsTest extends TestCase
{
    public function testEqualValuesFail(): void
    {
        $result = $this->check(
            ['s1', 's2'],
            [
                's1' => ['kind' => 'value', 'type' => 'string', 'value' => '2b5d3c1e-8f4a-4c6b-9d2e-1a3f5b7c9d0e'],
                's2' => ['kind' => 'value', 'type' => 'string', 'value' => '2b5d3c1e-8f4a-4c6b-9d2e-1a3f5b7c9d0e'],
            ],
        );

        self::assertSame('failed', $result['status'] ?? null);
        $reason = $result['reason'] ?? null;
        self::assertIsString($reason);
        self::assertStringContainsString('returned the same value', $reason);
    }

    public function testDistinctValuesPass(): void
    {
        $result = $this->check(
            ['s1', 's2'],
            [
                's1' => ['kind' => 'value', 'type' => 'string', 'value' => '2b5d3c1e-8f4a-4c6b-9d2e-1a3f5b7c9d0e'],
                's2' => ['kind' => 'value', 'type' => 'string', 'value' => '6e8f0a2b-4c6d-4e8f-a0b2-c4d6e8f0a2b4'],
            ],
        );

        self::assertSame('passed', $result['status'] ?? null);
    }

    public function testAListedStepWithoutAValueFails(): void
    {
        self::assertSame('failed', $this->check(['missing'], [])['status'] ?? null);
        self::assertSame('failed', $this->check(['s2'], ['s2' => ['kind' => 'error', 'type' => 'RuntimeException', 'error' => ['class' => 'RuntimeException', 'message' => 'no value']]])['status'] ?? null);
    }

    /**
     * @param list<string> $stepIds
     * @param array<string, array<string, mixed>> $steps
     *
     * @return array<string, mixed>
     */
    private function check(array $stepIds, array $steps): array
    {
        return Checker::resultForScenario(
            ['expect' => ['distinctSteps' => $stepIds]],
            ['kind' => 'scenario', 'pass' => 'in-process', 'steps' => $steps, 'requests' => []],
        );
    }
}
