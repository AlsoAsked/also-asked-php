<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ApiException;
use AlsoAsked\Api\Exception\ApiTimeoutException;
use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Exception\UnexpectedResponseException;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Error\ErrorFactory;
use AlsoAsked\Api\Internal\Error\Messages;
use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Internal\Http\Transport\Transport;
use AlsoAsked\Api\Internal\Http\Transport\TransportFailure;
use AlsoAsked\Api\Internal\Operation\ResponseReader;
use AlsoAsked\Api\Internal\Retry\Policy;
use AlsoAsked\Api\Internal\Retry\Requester;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Time\Deadlines;
use AlsoAsked\Api\Internal\Tuning;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\SearchOptions;
use AlsoAsked\Api\Tests\Conformance\ScriptedBody;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The retry and error paths the scenarios leave out, driven by small scripted transports on virtual time.
 *
 * @internal
 */
#[CoversClass(Deadlines::class)]
#[CoversClass(ErrorFactory::class)]
#[CoversClass(Messages::class)]
#[CoversClass(Policy::class)]
#[CoversClass(Requester::class)]
#[CoversClass(ResponseReader::class)]
final class RetryPathsTest extends TestCase
{
    public function testARedirectWithoutALocationIsNamedAsSuch(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(302, [], ''));

        try {
            $client->getAccount();
            self::fail('A redirect is an error');
        } catch (UnexpectedResponseException $error) {
            self::assertStringContainsString('without a Location header', $error->getMessage());
        }
    }

    public function testACloudflareBodyGivesItsRayIdWhenTheHeaderIsMissing(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(403, [['Content-Type', 'application/json']], '{"status":403,"error_code":1020,"ray_id":"abc123"}'));

        try {
            $client->getAccount();
            self::fail('A 403 is an error');
        } catch (ApiException $error) {
            self::assertSame('abc123', $error->rayId);
            self::assertStringContainsString('Ray ID abc123', $error->getMessage());
        }
    }

    public function testAnUntyped403WithNoContentTypeSaysSo(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(403, [], 'blocked'), maxRetries: 0);

        try {
            $client->getAccount();
            self::fail('A 403 is an error');
        } catch (ApiException $error) {
            self::assertStringContainsString('before it reached the AlsoAsked API (403, no content type).', $error->getMessage());
        }
    }

    public function testAnEncodingTheSdkCannotDecodeIsNamed(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(502, [['Content-Encoding', 'br']], 'garbage'), maxRetries: 0);

        try {
            $client->getAccount();
            self::fail('A 502 is an error');
        } catch (ApiException $error) {
            self::assertStringContainsString("Content-Encoding 'br'", $error->getMessage());
        }
    }

    public function testIterateSearchesBoundsEachPageByItsDeadline(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $pages = 0;
        $client = $this->client(static function () use ($clock, &$pages): Reply {
            $clock->sleep(0.6);
            ++$pages;
            $items = $pages < 3 ? '[{"id":"a'.$pages.'"}]' : '[]';

            return self::reply(200, [['Content-Type', 'application/json']], '{"results":'.$items.',"total":2,"page":'.$pages.'}');
        }, clock: $clock);

        $ids = [];
        foreach ($client->iterateSearches(count: 1, deadline: 1) as $summary) {
            $ids[] = $summary->id;
        }

        self::assertSame(['a1', 'a2'], $ids);
    }

    public function testATextThatIsNotUtf8IsRejectedBeforeAnythingIsSent(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): never {
            ++$sent;

            throw new TransportFailure('unreachable');
        });

        foreach ([['terms', static fn () => $client->startSearch("a\xE9")], ['terms', static fn () => $client->performSearch(['ok', "\xFF"])], ['language', static fn () => $client->startSearch('ok', new SearchOptions(language: "e\xFFn"))]] as [$argument, $call]) {
            try {
                $call();
                self::fail('Invalid UTF-8 is an invalid argument');
            } catch (InvalidArgumentException $error) {
                self::assertSame($argument, $error->argument);
            }
        }
        self::assertSame(0, $sent);
    }

    public function testATermListThatIsNotAListOfStringsIsRejected(): void
    {
        $client = $this->client(static fn (): never => throw new TransportFailure('unreachable'));

        foreach ([[], ['a' => 'b'], [1]] as $terms) {
            try {
                // The point of the test is an argument the signature forbids.
                $client->startSearch($terms); // @phpstan-ignore argument.type
                self::fail('The terms must be a non-empty list of strings');
            } catch (InvalidArgumentException $error) {
                self::assertSame('terms', $error->argument);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $client->startSearch('ok', new SearchOptions(coordinates: new Coordinates(NAN, 0.0)));
    }

    public function testADeadlineCanBeAPointInTimeButNotAnInvalidNumber(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $client = $this->client(static fn (): Reply => self::reply(200, [], '{}'), clock: $clock);

        $passed = false;

        try {
            $client->getAccount(deadline: new \DateTimeImmutable('@1796126399'));
        } catch (ApiTimeoutException) {
            $passed = true;
        }
        self::assertTrue($passed, 'A point in time that has passed ends the call');
        $this->expectException(InvalidArgumentException::class);
        $client->getAccount(deadline: -1);
    }

    public function testADeadlineThatPassesDuringARetrySleepEndsTheCall(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $client = $this->client(static function () use ($clock): never {
            $clock->sleep(0.9);

            throw new TransportFailure('reset');
        }, clock: $clock);

        $this->expectException(ApiTimeoutException::class);
        $this->expectExceptionMessageMatches("/The call's deadline passed/");
        $client->getAccount(deadline: 1);
    }

    public function testADeadlineThatPassesBeforeTheNextAttemptEndsTheCall(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $client = $this->client(static function () use ($clock): never {
            $clock->sleep(2);

            throw new TransportFailure('reset');
        }, clock: $clock);

        $this->expectException(ApiTimeoutException::class);
        $client->getAccount(deadline: 1);
    }

    public function testAKeyedPostThatOutlivesItsDeadlineAfterAnAmbiguousAttemptIsOutcomeUnknown(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $client = $this->client(static function () use ($clock): never {
            $clock->sleep(0.9);

            throw new TransportFailure('reset');
        }, clock: $clock);

        try {
            $client->startSearch('one', new SearchOptions(depth: 3, idempotencyKey: 'key-1'), deadline: 1);
            self::fail('The deadline ends the call');
        } catch (SearchOutcomeUnknownException $error) {
            self::assertSame('key-1', $error->idempotencyKey);
            self::assertNull($error->searchInputs->options?->idempotencyKey);
            self::assertSame(3, $error->searchInputs->options->depth ?? null);
        }
    }

    public function testAnIntegerFieldReadsAnyJsonNumberAndNeverASilentZero(): void
    {
        $body = '{"results":[],"total":110.0,"page":1.1e2}';
        $page = $this->client(static fn (): Reply => self::reply(200, [['Content-Type', 'application/json']], $body))->listSearches();
        self::assertSame(110, $page->total);
        self::assertSame(110, $page->page);

        $body = '{"results":[],"total":9223372036854775808,"page":-9223372036854775809}';
        $page = $this->client(static fn (): Reply => self::reply(200, [['Content-Type', 'application/json']], $body))->listSearches();
        self::assertSame(PHP_INT_MAX, $page->total);
        self::assertSame(PHP_INT_MIN, $page->page);
    }

    public function testATypedBodyOnTheWrongStatusDoesNotProveThatNoSearchExists(): void
    {
        $calls = 0;
        $client = $this->client(static function () use (&$calls): Reply {
            if (++$calls === 1) {
                throw new TransportFailure('reset');
            }

            return self::reply(503, [['Content-Type', 'application/json']], '{"status":"invalid_body"}');
        }, maxRetries: 1);

        $this->expectException(SearchOutcomeUnknownException::class);
        $client->startSearch('one', new SearchOptions(idempotencyKey: 'key-1'));
    }

    public function testATypedInvalidBodyOnItsOwnStatusProvesThatNoSearchExists(): void
    {
        $calls = 0;
        $client = $this->client(static function () use (&$calls): Reply {
            if (++$calls === 1) {
                throw new TransportFailure('reset');
            }

            return self::reply(400, [['Content-Type', 'application/json']], '{"status":"invalid_body"}');
        }, maxRetries: 1);

        try {
            $client->startSearch('one', new SearchOptions(idempotencyKey: 'key-1'));
            self::fail('A 400 is an error');
        } catch (ApiException $error) {
            self::assertSame(400, $error->statusCode);
        }
    }

    public function testAConflictAnsweredAfterItsBudgetEndsInOutcomeUnknown(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $client = $this->client(static function () use ($clock): Reply {
            $clock->sleep(16);

            return self::reply(409, [['Content-Type', 'application/json'], ['Retry-After', '1']], '{"status":"idempotency_key_in_progress"}');
        }, clock: $clock);

        try {
            $client->startSearch('one', new SearchOptions(idempotencyKey: 'key-1'));
            self::fail('The conflict budget is spent');
        } catch (SearchOutcomeUnknownException $error) {
            self::assertStringContainsString('usable again within 6 minutes', $error->getMessage());
        }
    }

    public function testAPollWithABodyThatIsNotJsonIsAnUnexpectedResponse(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(200, [['Content-Type', 'text/html']], '<html>'), maxRetries: 0);

        $this->expectException(UnexpectedResponseException::class);
        $client->waitForSearch('9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba');
    }

    public function testABodyThatIsJsonButNotAnObjectLeavesTheTypeUnset(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(502, [['Content-Type', 'application/json']], '"oops"'), maxRetries: 0);

        try {
            $client->getAccount();
            self::fail('A 502 is an error');
        } catch (ApiException $error) {
            self::assertNull($error->type);
        }
    }

    public function testAnExcerptCutsAtFiveHundredCodePointsAndReplacesInvalidBytes(): void
    {
        $excerpt = Messages::excerpt(\str_repeat('é', 600)."\xFF");

        self::assertSame(500, \preg_match_all('/./su', $excerpt));
        self::assertStringContainsString("\u{FFFD}", Messages::excerpt("a\xFFb"));
    }

    /**
     * @param \Closure(Request): Reply $script
     */
    private function client(\Closure $script, int $maxRetries = 2, ?VirtualClock $clock = null): AlsoAskedClient
    {
        $transport = new class($script) implements Transport {
            /**
             * @param \Closure(Request): Reply $script
             */
            public function __construct(private readonly \Closure $script) {}

            #[\Override]
            public function send(Request $request): Reply
            {
                return ($this->script)($request);
            }
        };
        $config = new Config('aa-sandbox-conformance0000000000000000000000000000', Environment::Sandbox, 'http://127.0.0.1/v1.1', new Tuning(null, $maxRetries, 60, null));

        return ClientFactory::create($config, $transport, new Seams($clock ?? new VirtualClock(1_796_126_400.0), static fn (): float => 0.0));
    }

    /**
     * @param list<array{string, string}> $headers
     */
    private static function reply(int $status, array $headers, string $body): Reply
    {
        return new Reply($status, $headers, new ScriptedBody($body === '' ? [] : [$body]));
    }
}
