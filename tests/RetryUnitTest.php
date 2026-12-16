<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Internal\Operation\SearchState;
use AlsoAsked\Api\Internal\Retry\Action;
use AlsoAsked\Api\Internal\Retry\ActionKind;
use AlsoAsked\Api\Internal\Retry\AttemptLog;
use AlsoAsked\Api\Internal\Retry\Call;
use AlsoAsked\Api\Internal\Retry\DeleteCall;
use AlsoAsked\Api\Internal\Retry\GetCall;
use AlsoAsked\Api\Internal\Retry\Limits;
use AlsoAsked\Api\Internal\Retry\Policy;
use AlsoAsked\Api\Internal\Retry\SearchLedger;
use AlsoAsked\Api\Internal\Retry\SearchPoll;
use AlsoAsked\Api\Internal\Retry\SearchPost;
use AlsoAsked\Api\Internal\Retry\Sent;
use AlsoAsked\Api\Internal\Retry\Tries;
use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Internal\Time\Deadline;
use AlsoAsked\Api\Internal\Time\Moment;
use AlsoAsked\Api\Internal\Time\SystemClock;
use AlsoAsked\Api\SearchInputs;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The retry layer's parts on their own: the kinds of call, the policy that reads them, the log of the attempts and the
 * bounds they answer to.
 *
 * @internal
 */
#[CoversClass(Action::class)]
#[CoversClass(AttemptLog::class)]
#[CoversClass(CallBounds::class)]
#[CoversClass(DeleteCall::class)]
#[CoversClass(GetCall::class)]
#[CoversClass(Moment::class)]
#[CoversClass(Policy::class)]
#[CoversClass(SearchPoll::class)]
#[CoversClass(SearchPost::class)]
#[CoversClass(SystemClock::class)]
final class RetryUnitTest extends TestCase
{
    private const START = 1_796_126_400.0;

    public function testEachKindOfCallSaysWhatIsSpecialAboutIt(): void
    {
        $clock = new VirtualClock(self::START);
        $limits = new Limits(30.0, true, 2, 60.0);
        $bounds = CallBounds::of(new Deadline($clock, 100.0));

        $get = new GetCall('/search', '/search?page=2', $limits, $bounds, 2);
        self::assertSame(['GET', '/search', '/search?page=2', 2], [$get->method(), $get->path(), $get->target(), $get->resumePage()]);
        self::assertFalse($get->createsSearch());
        self::assertFalse($get->waitsOutRateLimit());
        self::assertNull($get->conflictBound());
        self::assertNull($get->confirmation(5.0));
        self::assertNull($get->searchId());
        self::assertNull($get->search());
        self::assertNull($get->idempotencyKey());

        $delete = new DeleteCall('s-1', $limits, $bounds);
        self::assertSame('DELETE', $delete->method());
        $confirmation = $delete->confirmation(5.0);
        self::assertSame(['GET', '/search/s-1', 5.0, $limits->maxRetries], [$confirmation->method(), $confirmation->target(), $confirmation->limits()->requestTimeout, $confirmation->limits()->maxRetries]);
        self::assertSame($bounds, $confirmation->bounds());

        $poll = new SearchPoll('s-1', $limits, $bounds, $this->context('k'));
        self::assertSame('s-1', $poll->searchId());
        self::assertSame('k', $poll->idempotencyKey());
        self::assertTrue($poll->waitsOutRateLimit());
        self::assertFalse($poll->createsSearch());
        self::assertSame([], $poll->payload(7.0, new AttemptLog($poll, self::START))->headers);
    }

    public function testASearchPostSendsAsyncWhenTheTimeLeftIsShort(): void
    {
        $clock = new VirtualClock(self::START);
        $limits = new Limits(130.0, true, 2, 60.0);
        $post = static fn (float $seconds, ?string $key = 'k'): SearchPost => new SearchPost($limits, CallBounds::of(new Deadline($clock, $seconds), new Deadline($clock, 1200.0)), ['terms' => ['a']], self::contextOf($key), null);
        $payload = static function (SearchPost $call, float $timeout, ?AttemptLog $log = null): bool {
            $decoded = \json_decode((string) $call->payload($timeout, $log ?? new AttemptLog($call, self::START))->json, true);

            return \is_array($decoded) && ($decoded['async'] ?? null) === true;
        };

        self::assertFalse($payload($post(500.0), 130.0));
        self::assertTrue($payload($post(500.0), 99.0));
        self::assertTrue($payload($post(99.0), 130.0));
        $long = $post(500.0);
        $log = new AttemptLog($long, self::START);
        $log->markAmbiguous();
        $log->markAsync();
        self::assertTrue($payload($long, 130.0, $log));
        $capped = $post(500.0)->payload(99.0, new AttemptLog($long, self::START));
        self::assertSame(30.0, $capped->timeout);
        self::assertSame(['Content-Type' => 'application/json', 'Idempotency-Key' => 'k'], $capped->headers);
        self::assertSame(['Content-Type' => 'application/json'], $post(500.0, null)->payload(130.0, new AttemptLog($long, self::START))->headers);
        self::assertTrue($long->createsSearch());
        self::assertSame('POST', $long->method());
    }

    public function testThePolicyClassifiesResponsesByStatusAndKindOfCall(): void
    {
        $limits = new Limits(30.0, false, 2, 10.0);
        $bounds = CallBounds::of();
        $get = new GetCall('/account', '/account', $limits, $bounds);
        $post = new SearchPost($limits, $bounds, ['terms' => ['a']], $this->context('k'), null);
        $poll = new SearchPoll('s-1', $limits, $bounds, $this->context('k'));
        $draw = static fn (): float => 0.5;
        $classify = static fn (Call $call, int $status, string $body = '', ?float $retryAfter = null): Action => Policy::classify(new Response($status, [], $body), $call, new Tries(2, 3, 2), $retryAfter, $draw);

        self::assertSame(ActionKind::Done, $classify($get, 204)->kind);
        self::assertSame(ActionKind::Raise, $classify($get, 302)->kind);
        self::assertSame(ActionKind::Raise, $classify($get, 404)->kind);
        self::assertSame(ActionKind::Raise, $classify($get, 525)->kind);
        self::assertSame(ActionKind::Raise, $classify($get, 600)->kind);
        self::assertSame(ActionKind::Raise, $classify($post, 600)->kind);

        $server = $classify($post, 500);
        self::assertTrue($server->ambiguous);
        self::assertSame(1.5, $server->delay);
        self::assertFalse($classify($post, 500, '{"status":"internal_server"}')->ambiguous);
        self::assertFalse($classify($get, 502)->ambiguous);

        $conflict = $classify($post, 409, '{"status":"idempotency_key_in_progress"}', 1.0);
        self::assertTrue($conflict->conflict);
        self::assertTrue($conflict->ambiguous);
        self::assertSame(4.5, $conflict->delay);
        self::assertSame(ActionKind::Raise, $classify($post, 409, '<html>409</html>', 1.0)->kind);
        self::assertSame(ActionKind::Raise, $classify($post, 409, '{"message":"conflict"}')->kind);
        self::assertSame(ActionKind::Raise, $classify($get, 409)->kind);

        self::assertTrue($classify($get, 429, '', 3.0)->rateLimited);
        self::assertSame(3.5, $classify($get, 429, '', 3.0)->delay);
        self::assertSame(1.5, $classify($get, 429)->delay);
        self::assertSame(ActionKind::Raise, $classify($get, 429, '', 11.0)->kind);
        self::assertSame(ActionKind::Retry, $classify($poll, 429, '', 600.0)->kind);
        self::assertSame(8.0 * 0.75 + 0.0, Policy::backoff(10, 0.5));
    }

    public function testTheAttemptLogKeepsWhatTheAttemptsLeft(): void
    {
        $post = new SearchPost(new Limits(30.0, true, 2, 60.0), CallBounds::of(), ['terms' => ['a']], $this->context('k'), null);
        $log = new AttemptLog($post, self::START);

        self::assertSame(0, $log->attempts());
        self::assertNull($log->waitMeta(), 'before an attempt, the search\'s last poll, of which there is none');
        self::assertNull($log->unknownOutcome());
        self::assertSame(' No response; last attempt sent at 2026-12-01T12:00:00Z, POST /search.', $log->identity()->suffix());
        $log->beginAttempt();
        $log->recordSent(new Sent(new Response(500, [['X-Request-Id', 'r-1'], ['CF-Ray', 'ray-1']], '', self::START + 2.0), false, null, self::START + 1.0));
        $log->recordSent(new Sent(new Response(500, [['X-Request-Id', '']], ''), false, null, self::START + 1.0));
        $log->recordSent(new Sent(null, true, null, self::START + 3.0));

        self::assertSame(['r-1'], $log->identity()->requestIds);
        self::assertSame(['ray-1'], $log->identity()->rayIds);
        self::assertNotNull($log->lastResponseMeta(), 'a lost attempt keeps the last response');
        self::assertNull($log->lastResponseMeta()->rayId, 'the last response had no CF-Ray; an earlier one did');
        self::assertNull($log->lastResponseRetryAfter());
        self::assertSame([1, 1], [$log->tries()->retry, $log->tries()->conflict]);
        $log->markAmbiguous();
        $log->markAsync();
        $log->retryableFailure();
        $log->countConflict();
        self::assertSame(1, $log->countRetry());
        self::assertSame(1, $log->retries());
        self::assertSame([2, 2], [$log->tries()->retry, $log->tries()->conflict]);
        self::assertTrue($log->hadRetryableFailure());
        self::assertTrue($log->ambiguous());
        self::assertTrue($post->search()->ambiguous());
        self::assertTrue($log->sendsAsync());
        self::assertFalse($log->facts()->lastResponseConflict);
        $unknown = $log->unknownOutcome();
        self::assertNotNull($unknown);
        self::assertSame('k', $unknown->key);
        self::assertSame(1, $log->facts()->attempts);
        self::assertSame($post, $log->call());
        self::assertSame($log->lastResponseMeta(), $log->waitMeta(), 'after an attempt, the request\'s own last response');
    }

    public function testALostAttemptLeavesTheLastConflictResponseInPlace(): void
    {
        $post = new SearchPost(new Limits(30.0, true, 2, 60.0), CallBounds::of(), ['terms' => ['a']], $this->context('k'), null);
        $log = new AttemptLog($post, self::START);

        $log->beginAttempt();
        $log->recordSent(new Sent(new Response(409, [], '{"status":"idempotency_key_in_progress"}', self::START), false, null, self::START));
        self::assertTrue($log->facts()->lastResponseConflict);
        $log->beginAttempt();
        $log->recordSent(new Sent(null, true, null, self::START + 1.0));
        self::assertTrue($log->facts()->lastResponseConflict, 'a later attempt without a response keeps the last response');
    }

    public function testAnotherResponseAfterAConflictClearsTheConflictMessage(): void
    {
        $post = new SearchPost(new Limits(30.0, true, 2, 60.0), CallBounds::of(), ['terms' => ['a']], $this->context('k'), null);
        $log = new AttemptLog($post, self::START);

        $log->beginAttempt();
        $log->recordSent(new Sent(new Response(409, [], '{"status":"idempotency_key_in_progress"}', self::START), false, null, self::START));
        $log->beginAttempt();
        $log->recordSent(new Sent(new Response(409, [], '{"message":"proxy conflict"}', self::START + 1.0), false, null, self::START + 1.0));
        self::assertFalse($log->facts()->lastResponseConflict);
    }

    public function testAGetNeverBecomesAmbiguous(): void
    {
        $get = new GetCall('/account', '/account', new Limits(30.0, true, 2, 60.0), CallBounds::of());
        $log = new AttemptLog($get, self::START);

        $log->markAmbiguous();
        $log->markAsync();

        self::assertFalse($log->ambiguous());
        self::assertFalse($log->sendsAsync());
    }

    public function testASearchPollEncodesItsSearchIdInThePath(): void
    {
        $poll = new SearchPoll('x/../../account?q', new Limits(30.0, true, 2, 60.0), CallBounds::of(), $this->context(null));

        self::assertSame('/search/x%2F..%2F..%2Faccount%3Fq', $poll->path());
        self::assertSame($poll->path(), $poll->target());
        self::assertSame('x/../../account?q', $poll->searchId());
    }

    public function testBoundsAnswerForTheNearestOfTheirDeadlines(): void
    {
        $clock = new VirtualClock(self::START);
        $near = new Deadline($clock, 5.0);
        $far = new Deadline($clock, 50.0);
        $bounds = CallBounds::of($far, null, $near);

        self::assertSame(5.0, $bounds->remaining());
        self::assertNull(CallBounds::of()->remaining());
        self::assertFalse($bounds->expired());
        self::assertSame(2.0, $bounds->cut(2.0));
        self::assertSame(5.0, $bounds->cut(9.0));
        self::assertSame(9.0, CallBounds::of()->cut(9.0));
        self::assertSame([2.0, false], $bounds->boundedDelay(2.0));
        self::assertSame([5.0, true], $bounds->boundedDelay(5.0));
        self::assertSame([7.0, false], CallBounds::of()->boundedDelay(7.0));
        self::assertSame(1.0, $bounds->with(new Deadline($clock, 1.0))->remaining());
        self::assertSame(5.0, $bounds->with(null)->remaining());
        $clock->sleep(5.0);
        self::assertTrue($bounds->expired());
        self::assertSame([0.0, true], $bounds->boundedDelay(1.0));
    }

    public function testMomentsAreDatesAndText(): void
    {
        $date = Moment::at(self::START + 0.25);

        self::assertSame('2026-12-01T12:00:00.250000+00:00', $date->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('2026-12-01T12:00:00Z', Moment::rfc3339($date->setTimezone(new \DateTimeZone('Europe/London'))));
        self::assertSame('2026-12-01T12:00:00Z', Moment::rfc3339At(self::START + 0.9));

        foreach ([NAN, INF, -INF, 1e20] as $seconds) {
            try {
                Moment::at($seconds);
                self::fail('a moment needs finite seconds');
            } catch (\LogicException $refusal) {
                self::assertStringContainsString('within the range', $refusal->getMessage());
            }
        }
    }

    public function testTheSystemClockTellsTheTimeAndSleeps(): void
    {
        $clock = new SystemClock();
        $before = $clock->monotonic();

        $clock->sleep(0.0);
        $clock->sleep(0.05);

        self::assertGreaterThan(1_700_000_000.0, $clock->now());
        self::assertGreaterThanOrEqual($before, $clock->monotonic());
        self::assertGreaterThanOrEqual($before + 0.045, $clock->monotonic());
    }

    private function context(?string $key): SearchLedger
    {
        return self::contextOf($key);
    }

    private static function contextOf(?string $key): SearchLedger
    {
        $now = new \DateTimeImmutable('@1796126400');

        return $key === null
            ? SearchState::waiting($now)
            : SearchState::posting($key, new SearchInputs(['a'], null), $now, false);
    }
}
