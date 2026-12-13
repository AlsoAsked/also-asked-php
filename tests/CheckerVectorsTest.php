<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Tests\Conformance\CheckerVectors;
use AlsoAsked\Api\Tests\Conformance\Normaliser;
use AlsoAsked\Api\Tests\Conformance\ScriptedTransport;
use AlsoAsked\Api\Tests\Conformance\Support;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The vectors of `scenarios/checker-vectors.json` through the conformance runner's own matchers, and the matcher's
 * handling of `$absent`.
 *
 * @internal
 */
#[CoversNothing]
final class CheckerVectorsTest extends TestCase
{
    #[DataProvider('provideTheRunnersMatcherJudgesTheVectorCases')]
    public function testTheRunnersMatcherJudgesTheVector(string $id): void
    {
        $verdict = CheckerVectors::judge($id);

        self::assertSame($verdict['mustFail'], $verdict['failures'] !== [], "{$id}: ".\implode('; ', $verdict['failures']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTheRunnersMatcherJudgesTheVectorCases(): iterable
    {
        if (!Support::present()) {
            return;
        }
        foreach (CheckerVectors::ids() as $id) {
            yield $id => [$id];
        }
    }

    public function testNoScenarioStatesAKeyThatHasNoMatcher(): void
    {
        foreach (CheckerVectors::UNREACHABLE as $key) {
            self::assertFalse(CheckerVectors::schemaNames($key), "The scenario schema now has {$key}: give the runner a matcher");
        }
    }

    public function testAnAbsentExpectationMatchesAMissingOrNullKeyAtEveryLevel(): void
    {
        self::assertTrue(Normaliser::match(['terms' => ['a']], ['terms' => ['a'], 'language' => '$absent']));
        self::assertTrue(Normaliser::match(['terms' => ['a'], 'language' => null], ['language' => '$absent']));
        self::assertTrue(Normaliser::match(['inputs' => ['depth' => 3]], ['inputs' => ['depth' => 3, 'coordinates' => '$absent']]));
        self::assertTrue(Normaliser::match(['items' => [['a' => 1]]], ['items' => [['a' => 1, 'b' => '$absent']]]));
        self::assertFalse(Normaliser::match(['language' => 'en'], ['language' => '$absent']));
        self::assertFalse(Normaliser::match([], ['language' => null]));
        self::assertSame([], Normaliser::missing(['terms' => ['a']], ['language' => '$absent', 'terms' => ['a']]));
        self::assertSame(['value.language: "en" != "$absent"'], Normaliser::missing(['language' => 'en'], ['language' => '$absent']));
    }

    public function testAHeaderSentTwiceIsNotSentExactlyOnce(): void
    {
        self::assertSame([], ScriptedTransport::exactlyOnceProblems(['User-Agent'], ['user-agent' => 'a']));
        self::assertNotSame([], ScriptedTransport::exactlyOnceProblems(['User-Agent'], ['User-Agent' => 'a', 'user-agent' => 'b']));
        self::assertNotSame([], ScriptedTransport::exactlyOnceProblems(['User-Agent'], []));
    }
}
