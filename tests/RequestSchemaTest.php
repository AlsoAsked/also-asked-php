<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Tests\Conformance\ScriptedTransport;
use AlsoAsked\Api\Tests\Conformance\Support;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The conformance runner compares request bodies with `spec/requests.json`: integer fields only as integers, number
 * fields by value.
 *
 * @internal
 */
#[CoversNothing]
final class RequestSchemaTest extends TestCase
{
    public function testAnIntegerFieldRejectsAFloat(): void
    {
        if (!Support::present()) {
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }
        $expected = ['terms' => ['a'], 'depth' => 3];

        self::assertNotSame([], $this->failures($expected, '{"terms":["a"],"depth":3.0}'));
        self::assertSame([], $this->failures($expected, '{"terms":["a"],"depth":3}'));
    }

    public function testANumberFieldComparesByValue(): void
    {
        if (!Support::present()) {
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }
        $expected = ['terms' => ['a'], 'latitude' => 0, 'longitude' => 0.0];

        self::assertSame([], $this->failures($expected, '{"terms":["a"],"latitude":0.0,"longitude":0}'));
    }

    public function testWithoutARequestSchemaTheExistingComparisonRemains(): void
    {
        if (!Support::present()) {
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }

        self::assertSame([], $this->failures(['x' => 1.0], '{"x":1}', '/account', 'GET'));
    }

    /**
     * @param array<string, mixed> $expectedBody
     *
     * @return list<string>
     */
    private function failures(array $expectedBody, string $actualBody, string $path = '/search', string $method = 'POST'): array
    {
        $scenario = ['exchanges' => [[
            'id' => 'x1',
            'request' => [
                'method' => $method,
                'path' => $path,
                'query' => [],
                'window' => [0, 100],
                'body' => ['json' => $expectedBody],
                'headers' => ['required' => [], 'forbidden' => [], 'exactlyOnce' => []],
            ],
            'reply' => ['status' => 200, 'body' => ['json' => []]],
        ]]];
        $transport = new ScriptedTransport($scenario, new VirtualClock(1_796_126_400.0), '/v1.1');
        $transport->send(new Request($method, 'http://127.0.0.1/v1.1'.$path, [], $actualBody, 60.0, 60.0, null));

        $failures = $transport->exchanges[0]['failures'] ?? null;
        if (!\is_array($failures)) {
            return [];
        }

        return \array_values(\array_map(
            static fn (mixed $failure): string => \is_scalar($failure) ? (string) $failure : '',
            $failures,
        ));
    }
}
