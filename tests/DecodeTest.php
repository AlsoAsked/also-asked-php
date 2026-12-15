<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Internal\Decode\AccountHydrator;
use AlsoAsked\Api\Internal\Decode\Coerce;
use AlsoAsked\Api\Internal\Decode\DecodeFailure;
use AlsoAsked\Api\Internal\Decode\FieldErrorHydrator;
use AlsoAsked\Api\Internal\Decode\Json;
use AlsoAsked\Api\Internal\Decode\SearchHydrator;
use AlsoAsked\Api\Internal\Decode\SearchPageHydrator;
use AlsoAsked\Api\Internal\Decode\WebhookEventHydrator;
use AlsoAsked\Api\Internal\Decode\WebhookV1Normaliser;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The decoding of the wire JSON: its parser, the lenient coercions, and one hydrator for each model.
 *
 * @internal
 */
#[CoversClass(AccountHydrator::class)]
#[CoversClass(Coerce::class)]
#[CoversClass(FieldErrorHydrator::class)]
#[CoversClass(Json::class)]
#[CoversClass(SearchHydrator::class)]
#[CoversClass(SearchPageHydrator::class)]
#[CoversClass(WebhookEventHydrator::class)]
#[CoversClass(WebhookV1Normaliser::class)]
final class DecodeTest extends TestCase
{
    public function testJsonRefusesWhatTheSdkNeverDecodes(): void
    {
        $bodies = [['', 'empty body'], ['  [1]', 'JSON array'], ['{"a":', 'not JSON']];
        foreach ($bodies as [$body, $reason]) {
            try {
                Json::parse($body);
                self::fail("{$body} should not parse");
            } catch (DecodeFailure $failure) {
                self::assertStringContainsString($reason, $failure->getMessage());
            }
        }
        self::assertSame(['a' => 1], Json::parse('{"a":1}'));
    }

    public function testAResponseRefusesToParseAnEncodingTheSdkCantDecode(): void
    {
        self::assertSame(['a' => 1], (new Response(200, [], '{"a":1}'))->json());
        $this->expectException(DecodeFailure::class);
        (new Response(200, [], '{}', 0.0, 'br'))->json();
    }

    public function testObjectsAndListsAreToldApart(): void
    {
        /** @var list<array{mixed, bool, bool}> $cases the value, whether it is an object and whether it is a list */
        $cases = [[[], true, true], [['a' => 1], true, false], [[1, 2], false, true], ['x', false, false]];
        foreach ($cases as [$value, $object, $list]) {
            self::assertSame($object, Json::isObject($value));
            self::assertSame($list, Json::isList($value));
        }

        try {
            Json::object([1], 'not an object');
            self::fail('A list is not an object');
        } catch (DecodeFailure $failure) {
            self::assertSame('not an object', $failure->getMessage());
        }
    }

    public function testNumbersAreCoercedToIntsAtTheLimits(): void
    {
        self::assertSame(110, Coerce::int(1.1e2));
        self::assertSame(3, Coerce::int(3.9));
        self::assertSame(PHP_INT_MAX, Coerce::int(1e30));
        self::assertSame(PHP_INT_MIN, Coerce::int(-1e30));
        self::assertSame(0, Coerce::int(NAN));
        self::assertNull(Coerce::nullableInt('7'));
        self::assertSame([1, 0, 4], Coerce::ints([1, 'x', 4.2]));
    }

    public function testTextsAndDatesFallBackToEmptyValues(): void
    {
        self::assertSame(['a', ''], Coerce::texts(['a', 3]));
        self::assertSame([], Coerce::texts('not a list'));
        self::assertSame([], Coerce::texts(['a' => 'object value']));
        self::assertNull(Coerce::date('2026-13-45 99:99'));
        self::assertNull(Coerce::date(12));
        self::assertNull(Coerce::date('0001-01-01T00:00:00+01:00'));
        self::assertNull(Coerce::date('9999-12-31T23:59:59-01:00'));
        self::assertSame('0001-01-01T00:00:00Z', Coerce::date('0001-01-01T01:00:00+01:00')?->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('9999-12-31T23:59:59Z', Coerce::date('9999-12-31T22:59:59-01:00')?->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('2026-12-01T10:30:00+00:00', Coerce::date('2026-12-01T10:30:00+00:00')?->format('c'));
        self::assertSame('1970-01-01T00:00:00+00:00', Coerce::dateOrEpoch(null)->format('c'));
        self::assertNull(Coerce::coordinates(['latitude' => 1, 'longitude' => 'x']));
        self::assertSame(1.5, Coerce::coordinates(['latitude' => 1.5, 'longitude' => 2])?->latitude);
    }

    public function testAnAccountNeedsAnId(): void
    {
        $meta = new ResponseMeta(null, null, null, null);
        $account = AccountHydrator::hydrate(['id' => 'a-1', 'name' => 'Ada', 'credits' => 3.0, 'plan_type' => 'free'], $meta);

        self::assertSame('a-1', $account->id);
        self::assertSame(3, $account->credits);
        self::assertSame('free', $account->planType->value);
        $this->expectException(DecodeFailure::class);
        AccountHydrator::hydrate(['name' => 'Ada'], $meta);
    }

    public function testASearchPageHoldsSummaries(): void
    {
        $meta = new ResponseMeta(null, null, null, null);
        $page = SearchPageHydrator::hydrate(['results' => [['id' => 's-1', 'terms' => ['a', 'b'], 'deleted' => true]], 'total' => 5, 'page' => 2], $meta);

        self::assertSame(['a', 'b'], self::at($page->results, 0)->terms);
        self::assertTrue(self::at($page->results, 0)->deleted);
        self::assertSame(5, $page->total);
        $this->expectException(DecodeFailure::class);
        SearchPageHydrator::hydrate(['results' => [['terms' => []]]], $meta);
    }

    public function testASearchHoldsItsQueriesAndTheirResultTree(): void
    {
        $search = SearchHydrator::hydrate([
            'id' => 's-1',
            'status' => 'success',
            'queries' => [['term' => 'beans', 'status' => 'success', 'results' => [['question' => 'q', 'position' => [1], 'results' => [['question' => 'child', 'position' => [1, 1]]]]]]],
        ]);

        $query = self::at($search->queries, 0);
        self::assertSame('child', self::at(self::at($query->results, 0)->results, 0)->question);
        self::assertTrue(SearchHydrator::isDeleted(['deleted' => true]));
        self::assertFalse(SearchHydrator::isDeleted('x'));
        $this->expectException(DecodeFailure::class);
        SearchHydrator::hydrate([]);
    }

    public function testAnObjectWhereAListBelongsDecodesAsAnEmptyList(): void
    {
        $search = SearchHydrator::hydrate([
            'id' => 's-1',
            'queries' => [
                ['term' => 'beans', 'results' => ['x' => ['question' => 'q']]],
            ],
        ]);
        $page = SearchPageHydrator::hydrate(['results' => ['x' => ['id' => 's-2']]], new ResponseMeta(null, null, null, null));

        self::assertSame([], self::at($search->queries, 0)->results);
        self::assertSame([], $page->results);
        self::assertSame([], SearchHydrator::hydrate(['id' => 's-1', 'queries' => ['x' => ['term' => 'beans']]])->queries);
    }

    public function testResultsDepthFirstKeepsEveryResultWhenCollectedWithKeys(): void
    {
        $leaf = static fn (string $question): array => ['question' => $question, 'results' => []];
        $search = SearchHydrator::hydrate([
            'id' => 's-1',
            'status' => 'success',
            'queries' => [
                ['term' => 'a', 'status' => 'success', 'results' => [['question' => 'a1', 'results' => [$leaf('a1x'), $leaf('a1y')]], $leaf('a2')]],
                ['term' => 'b', 'status' => 'success', 'results' => [['question' => 'b1', 'results' => [$leaf('b1x')]]]],
            ],
        ]);

        $questions = static fn (iterable $results): array => \array_map(static fn (Result $result): string => $result->question, \iterator_to_array($results, true));

        self::assertSame(['a1', 'a1x', 'a1y', 'a2', 'b1', 'b1x'], $questions($search->resultsDepthFirst()));
        self::assertSame(['a1', 'a1x', 'a1y', 'a2'], $questions(self::at($search->queries, 0)->resultsDepthFirst()));
        self::assertSame(['a1x', 'a1y'], $questions(self::at(self::at($search->queries, 0)->results, 0)->resultsDepthFirst()));
    }

    public function testFieldErrorsKeepTheirFieldAndMessage(): void
    {
        $errors = FieldErrorHydrator::hydrate([['field' => 'terms', 'message' => 'empty'], 'junk']);

        self::assertSame('terms', self::at($errors, 0)->field);
        self::assertNull(self::at($errors, 1)->field);
        self::assertSame([], FieldErrorHydrator::hydrate(null));
    }

    public function testAVersionOneWebhookBodyIsRebuiltAsVersionOnePointOne(): void
    {
        $child = ['question' => 'child', 'results' => []];
        $body = ['id' => 's-1', 'status' => 'success', 'queries' => [['term' => 'beans', 'results' => [['question' => 'parent', 'results' => [$child]], $child]]]];

        $event = WebhookEventHydrator::hydrate(\json_encode($body, JSON_THROW_ON_ERROR));

        self::assertSame('v1', $event->format->value);
        self::assertNull($event->eventId);
        $query = self::at($event->search->queries, 0);
        self::assertCount(1, $query->results);
        self::assertSame([1, 1], self::at(self::at($query->results, 0)->results, 0)->position);
        self::assertSame('success', $query->status->value);
    }

    public function testAVersionOnePointOneWebhookBodyKeepsItsEnvelope(): void
    {
        $event = WebhookEventHydrator::hydrate('{"event_id":"e-1","event_type":"search_succeeded","environment":"sandbox","id":"s-1"}');

        self::assertSame('v1.1', $event->format->value);
        self::assertSame('e-1', $event->eventId);
        self::assertSame('search_succeeded', $event->type?->value);
        self::assertSame('sandbox', $event->environment?->value);
    }

    public function testAnEventIdOrSearchIdThatIsNotAStringIsRefused(): void
    {
        foreach (['{"event_id":12,"id":"s-1"}', '{"event_id":null,"id":"s-1"}', '{"event_id":"e-1","id":12}'] as $body) {
            try {
                WebhookEventHydrator::hydrate($body);
                self::fail("{$body} should be refused");
            } catch (DecodeFailure) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAVersionOneBodyThatIsNotWellFormedIsRefused(): void
    {
        foreach ([
            [['id' => 's', 'queries' => 'x'], 'queries is not a list'],
            [['id' => 's', 'queries' => ['a' => ['term' => 'x']]], 'queries is not a list'],
            [['id' => 's', 'queries' => ['x']], 'queries[0] is not an object'],
            [['id' => 's', 'queries' => [['results' => ['a' => 1]]]], 'queries[0].results is not a list'],
            [['id' => 's', 'queries' => [['results' => ['x']]]], 'queries[0].results[0] is not an object'],
        ] as [$body, $reason]) {
            try {
                WebhookV1Normaliser::normalise($body);
                self::fail("{$reason} should fail");
            } catch (DecodeFailure $failure) {
                self::assertSame($reason, $failure->getMessage());
            }
        }
        $this->expectException(DecodeFailure::class);
        WebhookEventHydrator::hydrate('[1]');
    }

    public function testAVersionOneBodyKeepsItsQueriesOnlyForASuccessfulSearch(): void
    {
        $query = ['term' => 'a', 'results' => []];
        $success = WebhookV1Normaliser::normalise(['id' => 's', 'status' => 'success', 'queries' => [$query]]);
        $failed = WebhookV1Normaliser::normalise(['id' => 's', 'status' => 'error', 'queries' => [$query]]);

        self::assertSame([['term' => 'a', 'results' => [], 'status' => null]], $success['queries'] ?? 'missing');
        self::assertSame([], $failed['queries'] ?? 'missing');
        self::assertSame(['id' => 's', 'queries' => null], WebhookV1Normaliser::normalise(['id' => 's']));
    }

    /**
     * @template T
     *
     * @param list<T> $items
     *
     * @return T
     */
    private static function at(array $items, int $index): mixed
    {
        return $items[$index] ?? self::fail("There is no item {$index}");
    }
}
