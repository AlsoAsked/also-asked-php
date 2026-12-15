<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Enum\PlanTypeValue;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Testing\WebhookSigner;
use AlsoAsked\Api\Tests\Conformance\Forms;
use AlsoAsked\Api\Tests\Conformance\Runner;
use AlsoAsked\Api\Tests\Conformance\Support;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The conformance runner's secret and expectation checks fail when a leak or an unknown field is planted.
 *
 * @internal
 */
#[CoversNothing]
final class RunnerNegativeControlsTest extends TestCase
{
    private const string KEY = 'aa-sandbox-planted-key-0000000000000000';

    public function testAMessageLeakFailsTheErrorCheck(): void
    {
        $failures = $this->check(new \RuntimeException('failed with '.self::KEY), ['error' => ['class' => 'RuntimeException', 'secretsAbsent' => true]]);

        self::assertNotSame([], \array_filter($failures, static fn (string $failure): bool => \str_contains($failure, 'a secret appears')));
    }

    public function testALeakInThePreviousChainFailsTheErrorCheck(): void
    {
        $error = new \RuntimeException('outer', 0, new \LogicException('inner '.self::KEY));

        self::assertNotNull(Forms::leak($error, [self::KEY]));
    }

    public function testALeakInAValueFailsTheValueCheck(): void
    {
        $value = new class(self::KEY) {
            public function __construct(public string $secret) {}
        };

        self::assertNotSame([], $this->check($value, ['secretsAbsent' => true]));
    }

    public function testTheSigningKeyOfAVectorStepIsASecret(): void
    {
        $vector = Support::vector('missing-timestamp-header');
        $key = (new \ReflectionMethod(Runner::class, 'vectorKey'))->invoke(null, $vector);
        self::assertIsString($key);
        $scenario = ['client' => ['apiKey' => self::KEY], 'steps' => [['id' => 's1', 'call' => 'helper.verifyWebhook', 'args' => ['vector' => 'missing-timestamp-header']]]];

        $failures = $this->invoke('checkOutcome', ['s1', new \RuntimeException("bad signature with {$key}"), ['error' => ['class' => 'RuntimeException', 'secretsAbsent' => true]], $scenario]);

        self::assertNotSame([], \array_filter($failures, static fn (string $failure): bool => \str_contains($failure, 'a secret appears')));
    }

    public function testTheSigningHelperUsesTheSignedTimestampAndFallsBackToNow(): void
    {
        $body = '{"event":"test"}';
        $vector = [
            'body' => ['base64' => \base64_encode($body)],
            'signingKey' => 'signing-secret',
            'now' => 1_796_120_000,
            'signedWith' => ['signedTimestamp' => '1796126400'],
        ];
        $method = new \ReflectionMethod(Runner::class, 'signVector');

        self::assertSame(
            WebhookSigner::sign($body, 'signing-secret', 1_796_126_400),
            $method->invoke(null, $vector),
        );
        unset($vector['signedWith']);
        self::assertSame(
            WebhookSigner::sign($body, 'signing-secret', 1_796_120_000),
            $method->invoke(null, $vector),
        );
    }

    public function testALeakInAnArrayValueFailsTheValueCheck(): void
    {
        $failures = $this->check([self::KEY], ['secretsAbsent' => true]);

        self::assertNotSame([], \array_filter($failures, static fn (string $failure): bool => \str_contains($failure, 'a secret appears')));
    }

    public function testALeakInAScalarValueFailsTheValueCheck(): void
    {
        $failures = $this->check('failed with '.self::KEY, ['secretsAbsent' => true]);

        self::assertNotSame([], \array_filter($failures, static fn (string $failure): bool => \str_contains($failure, 'a secret appears')));
    }

    public function testFormsLeakCoversArraysAndScalars(): void
    {
        self::assertNotNull(Forms::leak([self::KEY], [self::KEY]));
        self::assertNotNull(Forms::leak('x'.self::KEY, [self::KEY]));
        self::assertNull(Forms::leak(['clean'], [self::KEY]));
    }

    public function testAnAbsentLeakPasses(): void
    {
        self::assertNull(Forms::leak(new \RuntimeException('clean'), [self::KEY]));
    }

    public function testAFieldInADebugFormFailsStringFormsOmit(): void
    {
        $account = new Account('acct-1', 'Ada', 'ada@example.com', new PlanTypeValue('free'), 1, 1, 0, new \DateTimeImmutable(), new \DateTimeImmutable(), new ResponseMeta(null, null, null, null));

        self::assertNotSame([], $this->invoke('omitted', ['step', $account, ['id']]));
        self::assertSame([], $this->invoke('omitted', ['step', $account, ['email', 'name']]));
    }

    public function testUnknownExpectationKeysFail(): void
    {
        $failures = $this->invoke('unknownExpectations', [['steps' => ['one' => ['value' => [], 'secretAbsent' => true]], 'extra' => 1]]);

        self::assertSame(['unknown expectation expect.extra', 'unknown expectation one.secretAbsent'], $failures);
    }

    /**
     * @param array<string, mixed> $expected
     *
     * @return list<string>
     */
    private function check(mixed $actual, array $expected): array
    {
        $scenario = ['client' => ['apiKey' => self::KEY]];

        return $this->invoke('checkOutcome', ['step', $actual, $expected, $scenario]);
    }

    /**
     * @param list<mixed> $arguments
     *
     * @return list<string>
     */
    private function invoke(string $method, array $arguments): array
    {
        $result = (new \ReflectionMethod(Runner::class, $method))->invokeArgs(null, $arguments);
        self::assertIsArray($result);

        return \array_map(static fn (mixed $failure): string => (string) (\is_scalar($failure) ? $failure : ''), \array_values($result));
    }
}
