<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\Runner;
use AlsoAsked\Api\Tests\Conformance\Support;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every conformance scenario that applies to PHP, in process on virtual time.
 *
 * @internal
 *
 * @coversNothing
 */
#[CoversNamespace('AlsoAsked\Api')]
final class ConformanceTest extends TestCase
{
    public function testCorpusIsPresent(): void
    {
        if (!Support::present()) {
            if (Support::inCi()) {
                self::fail('The conformance submodule is empty; run git submodule update --init');
            }
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }

        $listing = Support::listing();
        self::assertCount($listing['count'], $listing['scenarios']);
        foreach ($listing['scenarios'] as $entry) {
            self::assertFileExists(Support::root().'/'.$entry['file'], "The scenario {$entry['id']} is in the manifest");
        }
    }

    #[DataProvider('provideScenarioInProcessCases')]
    public function testScenarioInProcess(string $id, ?string $case): void
    {
        if ($id === '') {
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }
        $result = Runner::run($id, $case);

        if (\str_starts_with($id, 'controls/')) {
            self::assertSame('failed', $result['status'], "{$id} is a negative control and must fail");
            self::assertNotSame('', $result['reason'] ?? '');

            return;
        }

        self::assertSame('passed', $result['status'], $result['reason'] ?? '');
    }

    /**
     * @return iterable<string, array{string, null|string}>
     */
    public static function provideScenarioInProcessCases(): iterable
    {
        if (!Support::present()) {
            if (Support::inCi()) {
                throw new \RuntimeException('The conformance submodule is empty; run git submodule update --init');
            }

            yield 'the conformance submodule is not checked out' => ['', null];

            return;
        }
        foreach (Support::phpScenarios() as $item) {
            $tags = $item['entry']['tags'];
            if (\in_array('wire-only', $tags, true)) {
                continue;
            }
            $key = $item['id'].($item['case'] !== null ? '#'.$item['case'] : '');

            yield $key => [$item['id'], $item['case']];
        }
    }
}
