<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\BindingFailure;
use AlsoAsked\Api\Tests\Conformance\Runner;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The conformance runner's `$ref` bindings resolve step values, errors and meta, and an unresolved argument binding
 * fails the run instead of becoming null.
 *
 * @internal
 */
#[CoversNothing]
final class ConformanceBindingsTest extends TestCase
{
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
}
