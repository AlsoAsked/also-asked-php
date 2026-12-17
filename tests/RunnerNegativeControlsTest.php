<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Enum\PlanTypeValue;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Testing\WebhookSigner;
use AlsoAsked\Api\Tests\Conformance\Checker;
use AlsoAsked\Api\Tests\Conformance\Forms;
use AlsoAsked\Api\Tests\Conformance\Runner;
use AlsoAsked\Api\Tests\Conformance\Support;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The runner's secret and string forms fail when a leak or a wrong debug form is observed, through the central checker.
 *
 * @internal
 */
#[CoversNothing]
final class RunnerNegativeControlsTest extends TestCase
{
    private const string KEY = 'aa-sandbox-planted-key-0000000000000000';

    public function testAMessageLeakFailsTheErrorCheck(): void
    {
        $result = $this->checkStep(new \RuntimeException('failed with '.self::KEY), ['error' => ['class' => 'RuntimeException', 'secretsAbsent' => true]]);

        self::assertSame('failed', $result['status'] ?? null);
        self::assertStringContainsString('a secret appears', self::reason($result));
    }

    public function testALeakInThePreviousChainFailsTheErrorCheck(): void
    {
        $error = new \RuntimeException('outer', 0, new \LogicException('inner '.self::KEY));

        self::assertStringContainsString(self::KEY, \implode("\n", Forms::of($error)));
        $result = $this->checkStep($error, ['error' => ['class' => 'RuntimeException', 'secretsAbsent' => true]]);
        self::assertSame('failed', $result['status'] ?? null);
        self::assertStringContainsString('a secret appears', self::reason($result));
    }

    public function testALeakInAValueFailsTheValueCheck(): void
    {
        $value = new class(self::KEY) {
            public function __construct(public string $secret) {}
        };

        $result = $this->checkStep($value, ['secretsAbsent' => true]);
        self::assertSame('failed', $result['status'] ?? null);
        self::assertStringContainsString('a secret appears', self::reason($result));
    }

    public function testALeakInAnArrayValueFailsTheValueCheck(): void
    {
        $result = $this->checkStep([self::KEY], ['secretsAbsent' => true]);
        self::assertSame('failed', $result['status'] ?? null);
        self::assertStringContainsString('a secret appears', self::reason($result));
    }

    public function testALeakInAScalarValueFailsTheValueCheck(): void
    {
        $result = $this->checkStep('failed with '.self::KEY, ['secretsAbsent' => true]);
        self::assertSame('failed', $result['status'] ?? null);
        self::assertStringContainsString('a secret appears', self::reason($result));
    }

    public function testAnAbsentLeakPasses(): void
    {
        $result = $this->checkStep(new \RuntimeException('clean'), ['error' => ['class' => 'RuntimeException', 'secretsAbsent' => true]]);

        self::assertSame('passed', $result['status'] ?? null, self::reason($result));
    }

    public function testTheSigningKeyOfAVectorStepIsASecret(): void
    {
        $vector = Support::vector('missing-timestamp-header');
        $key = (new \ReflectionMethod(Runner::class, 'vectorKey'))->invoke(null, $vector);
        self::assertIsString($key);
        $scenario = [
            'client' => ['apiKey' => self::KEY],
            'steps' => [['id' => 's1', 'call' => 'helper.verifyWebhook', 'args' => ['vector' => 'missing-timestamp-header']]],
        ];
        $expected = ['error' => ['class' => 'RuntimeException', 'secretsAbsent' => true]];
        $observation = [
            'kind' => 'scenario',
            'pass' => 'in-process',
            'steps' => ['s1' => $this->observe(new \RuntimeException("bad signature with {$key}"), $expected)],
            'requests' => [],
        ];
        $scenario['expect'] = ['steps' => ['s1' => $expected]];
        $result = Checker::resultForScenario($scenario, $observation);

        self::assertSame('failed', $result['status'] ?? null);
        self::assertStringContainsString('a secret appears', self::reason($result));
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

    public function testAFieldInADebugFormFailsStringFormsOmit(): void
    {
        $account = new Account('acct-1', 'Ada', 'ada@example.com', new PlanTypeValue('free'), 1, 1, 0, new \DateTimeImmutable(), new \DateTimeImmutable(), new ResponseMeta(null, null, null, null));
        $failed = $this->checkStep($account, ['stringFormsOmit' => ['id']]);
        $passed = $this->checkStep($account, ['stringFormsOmit' => ['email', 'name']]);

        self::assertSame('failed', $failed['status'] ?? null);
        self::assertStringContainsString('stringFormsOmit', self::reason($failed));
        self::assertSame('passed', $passed['status'] ?? null, self::reason($passed));
    }

    public function testUnknownExpectationKeysFail(): void
    {
        $result = $this->checkStep([], ['value' => [], 'secretAbsent' => true]);

        self::assertSame('failed', $result['status'] ?? null);
        self::assertStringContainsString("unknown expectation key 'secretAbsent'", self::reason($result));
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function reason(array $result): string
    {
        $reason = $result['reason'] ?? null;

        return \is_string($reason) ? $reason : '';
    }

    /**
     * @param array<string, mixed> $expected
     *
     * @return array<string, mixed>
     */
    private function checkStep(mixed $actual, array $expected): array
    {
        $scenario = [
            'client' => ['apiKey' => self::KEY],
            'expect' => ['steps' => ['s1' => $expected]],
        ];
        $observation = [
            'kind' => 'scenario',
            'pass' => 'in-process',
            'steps' => ['s1' => $this->observe($actual, $expected)],
            'requests' => [],
        ];

        return Checker::resultForScenario($scenario, $observation);
    }

    /**
     * @param null|array<string, mixed> $expected
     *
     * @return array<string, mixed>
     */
    private function observe(mixed $actual, ?array $expected): array
    {
        $result = (new \ReflectionMethod(Runner::class, 'observeOutcome'))->invoke(null, $actual, $expected);
        self::assertIsArray($result);
        $out = [];
        foreach ($result as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }
}
