<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\BindingFailure;
use AlsoAsked\Api\Tests\Conformance\Runner;
use AlsoAsked\Api\Tests\Conformance\ScriptedTransport;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The conformance runner's `$ref` bindings: a bound header is compared with the recorded step value, and an unresolved
 * argument binding fails the run instead of becoming null.
 *
 * @internal
 */
#[CoversNothing]
final class ConformanceBindingsTest extends TestCase
{
    private const string KEY = 'aa-sandbox-conformance0000000000000000000000000000';

    public function testAMissingBoundHeaderFails(): void
    {
        $ref = ['$ref' => 's1.error.idempotencyKey'];

        self::assertNotSame([], $this->headerProblems(null, $ref, static fn (): array => ['found' => true, 'value' => 'key-1']));
        self::assertNotSame([], $this->headerProblems('key-1', $ref, static fn (): array => ['found' => false, 'value' => null]));
    }

    public function testAWrongBoundHeaderFails(): void
    {
        $ref = ['$ref' => 's1.error.idempotencyKey'];
        $resolve = static fn (): array => ['found' => true, 'value' => 'key-1'];

        self::assertSame([], $this->headerProblems('key-1', $ref, $resolve));
        self::assertNotSame([], $this->headerProblems('key-2', $ref, $resolve));
    }

    public function testARequiredPlaceholderMustBePresentAndUnknownPlaceholdersAreRejected(): void
    {
        $scenario = ['client' => ['apiKey' => self::KEY]];

        self::assertNotSame([], $this->headerProblems(null, '$any', null, $scenario));
        self::assertSame([], $this->headerProblems('anything', '$any', null, $scenario));
        self::assertSame([], $this->headerProblems(self::KEY, '$apiKey', null, $scenario));
        self::assertNotSame([], $this->headerProblems('wrong', '$apiKey', null, $scenario));
        self::assertNotSame([], $this->headerProblems('anything', '$notAPlaceholder', null, $scenario));
    }

    public function testAnUnresolvedArgumentBindingFailsAndValidPathsResolve(): void
    {
        $resolveOne = new \ReflectionMethod(Runner::class, 'resolveOne');

        try {
            $resolveOne->invoke(null, ['$ref' => 's9.error.idempotencyKey'], []);
            self::fail('A binding to a missing step must fail');
        } catch (BindingFailure $failure) {
            self::assertStringContainsString('s9.error.idempotencyKey', $failure->getMessage());
        }

        try {
            $resolveOne->invoke(null, ['$ref' => 's1.error.idempotencyKey'], ['s1' => ['id' => 'not an error']]);
            self::fail('A binding to an error the step did not raise must fail');
        } catch (BindingFailure $failure) {
            self::assertStringContainsString('s1.error.idempotencyKey', $failure->getMessage());
        }

        self::assertSame(2, $resolveOne->invoke(null, ['$ref' => 's1.value.page'], ['s1' => ['page' => 2]]));
    }

    /**
     * @param null|\Closure(string): array{found: bool, value: mixed} $resolve
     * @param null|array<string, mixed> $scenario
     *
     * @return list<string>
     */
    private function headerProblems(?string $actual, mixed $value, ?\Closure $resolve, ?array $scenario = null): array
    {
        $method = new \ReflectionMethod(ScriptedTransport::class, 'headerProblems');

        return self::strings($method->invoke(null, 'Idempotency-Key', $actual, $value, $resolve, $scenario));
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $failures): array
    {
        self::assertIsArray($failures);

        return \array_values(\array_map(static fn (mixed $failure): string => \is_scalar($failure) ? (string) $failure : '', $failures));
    }
}
