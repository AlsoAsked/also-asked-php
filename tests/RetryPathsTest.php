<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ApiConnectionException;
use AlsoAsked\Api\Exception\ApiException;
use AlsoAsked\Api\Exception\ApiTimeoutException;
use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Exception\MethodNotAllowedException;
use AlsoAsked\Api\Exception\NotFoundException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Exception\SearchWaitTimeoutException;
use AlsoAsked\Api\Exception\UnexpectedResponseException;
use AlsoAsked\Api\Exception\ValidationException;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Error\ErrorFactory;
use AlsoAsked\Api\Internal\Error\Messages;
use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\BodyStream;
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

    public function testACloudflareBodyRayIdIsKeptForEveryAttempt(): void
    {
        $attempt = 0;
        $client = $this->client(static function () use (&$attempt): Reply {
            ++$attempt;

            return self::reply(503, [['Content-Type', 'application/json']], '{"status":503,"ray_id":"ray-'.$attempt.'"}');
        }, maxRetries: 1);

        try {
            $client->getAccount();
            self::fail('A 503 is an error');
        } catch (ApiException $error) {
            self::assertSame(['ray-1', 'ray-2'], $error->rayIds);
            self::assertSame('ray-2', $error->rayId);
        }
    }

    public function testAHeaderAndBodyRayIdStayInAttemptOrder(): void
    {
        $attempt = 0;
        $client = $this->client(static function () use (&$attempt): Reply {
            return match (++$attempt) {
                1 => self::reply(503, [['Content-Type', 'application/json'], ['CF-Ray', 'header-a']], '{"status":503}'),
                default => self::reply(503, [['Content-Type', 'application/json']], '{"status":503,"ray_id":"ray-b"}'),
            };
        }, maxRetries: 1);

        try {
            $client->getAccount();
            self::fail('A 503 is an error');
        } catch (ApiException $error) {
            self::assertSame(['header-a', 'ray-b'], $error->rayIds);
            self::assertSame('ray-b', $error->rayId);
        }
    }

    public function testARedirectKeepsItsBodyRayId(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(302, [['Content-Type', 'application/json']], '{"status":302,"ray_id":"ray-redirect"}'), maxRetries: 0);

        try {
            $client->getAccount();
            self::fail('A redirect is an error');
        } catch (UnexpectedResponseException $error) {
            self::assertSame(['ray-redirect'], $error->rayIds);
            self::assertSame('ray-redirect', $error->rayId);
        }
    }

    public function testATimeoutAfterABodyRayResponseKeepsThatRayId(): void
    {
        $attempt = 0;
        $client = $this->client(static function () use (&$attempt): Reply {
            if (++$attempt === 1) {
                return self::reply(503, [['Content-Type', 'application/json']], '{"status":503,"ray_id":"ray-a"}');
            }

            throw new TransportFailure('timeout', true);
        }, maxRetries: 1);

        try {
            $client->getAccount();
            self::fail('A timeout on the retry is an error');
        } catch (ApiTimeoutException $error) {
            self::assertSame(['ray-a'], $error->rayIds);
            self::assertSame('ray-a', $error->rayId);
        }
    }

    public function testAnUnusableBodyRayIdCountsAsAbsent(): void
    {
        $bodies = [
            'empty' => '{"status":403,"ray_id":""}',
            'false' => '{"status":403,"ray_id":false}',
            'comma' => '{"status":403,"ray_id":"a,b"}',
            'fractional' => '{"status":403,"ray_id":1.5}',
            'integer' => '{"status":403,"ray_id":12345}',
            'decimal' => '{"status":403,"ray_id":1.0}',
            'exponent' => '{"status":403,"ray_id":1e3}',
            'large' => '{"status":403,"ray_id":12345678901234567890}',
        ];
        foreach ($bodies as $case => $body) {
            $client = $this->client(static fn (): Reply => self::reply(403, [['Content-Type', 'application/json']], $body), maxRetries: 0);

            try {
                $client->getAccount();
                self::fail('A 403 is an error');
            } catch (ApiException $error) {
                self::assertNull($error->rayId, $case);
                self::assertSame([], $error->rayIds, $case);
                self::assertStringContainsString('Ray ID unknown.', $error->getMessage(), $case);
            }
        }
    }

    public function testAnUnusableHeaderRayIdFallsBackToTheBody(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(503, [['Content-Type', 'application/json'], ['CF-Ray', 'a,b']], '{"status":503,"ray_id":"body-ray"}'), maxRetries: 0);

        try {
            $client->getAccount();
            self::fail('A 503 is an error');
        } catch (ApiException $error) {
            self::assertSame(['body-ray'], $error->rayIds);
            self::assertSame('body-ray', $error->rayId);
            self::assertStringContainsString('Ray ID body-ray', $error->getMessage());
        }
    }

    public function testA200BodyRayIdIsNotReadOnDecodeFailure(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(200, [['Content-Type', 'application/json']], '{"ray_id":"ok-ray"}'), maxRetries: 0);

        try {
            $client->getAccount();
            self::fail('A body without an account id is an error');
        } catch (UnexpectedResponseException $error) {
            self::assertNull($error->rayId);
            self::assertSame([], $error->rayIds);
        }
    }

    public function testAnUnknownOutcomeRedirectKeepsItsBodyRayId(): void
    {
        $attempt = 0;
        $client = $this->client(static function () use (&$attempt): Reply {
            if (++$attempt === 1) {
                throw new TransportFailure('reset');
            }

            return self::reply(302, [['Content-Type', 'application/json']], '{"status":302,"ray_id":"ray-b"}');
        }, maxRetries: 1);

        try {
            $client->startSearch('one', new SearchOptions(idempotencyKey: 'key-1'));
            self::fail('A redirect is an error');
        } catch (SearchOutcomeUnknownException $error) {
            self::assertSame(['ray-b'], $error->rayIds);
            self::assertSame('ray-b', $error->rayId);
        }
    }

    public function testANumericCloudflareRayIdIsAbsentFromTheMessage(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(403, [['Content-Type', 'application/json']], '{"status":403,"ray_id":12345}'), maxRetries: 0);

        try {
            $client->getAccount();
            self::fail('A 403 is an error');
        } catch (ApiException $error) {
            self::assertNull($error->rayId);
            self::assertSame([], $error->rayIds);
            self::assertStringContainsString('Ray ID unknown.', $error->getMessage());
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

    public function testAWaitTimeoutRightAfterThePostCarriesThePostsMetadata(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(
            200,
            [['Content-Type', 'application/json'], ['X-Request-Id', 'req_1'], ['CF-Ray', 'ray-1-LHR'], ['X-AlsoAsked-Credits', '9']],
            '{"id":"s-1","status":"running","queries":[]}',
        ));

        try {
            $client->performSearch(['a', 'b'], waitTimeout: 3);
            self::fail('A running search outlasts the wait timeout');
        } catch (SearchWaitTimeoutException $error) {
            self::assertSame('req_1', $error->requestId);
            self::assertSame('ray-1-LHR', $error->rayId);
            self::assertSame(9, $error->credits);
        }
    }

    public function testAnErrorWithoutAResponseCarriesTheLastRequestIdTheCallSaw(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            if (++$sent === 1) {
                return self::reply(500, [['Content-Type', 'application/json'], ['X-Request-Id', 'req_1']], '{"status":"internal_server"}');
            }

            throw new TransportFailure('reset');
        });

        try {
            $client->getAccount();
            self::fail('A reset on every retry is an error');
        } catch (ApiConnectionException $error) {
            self::assertSame(['req_1'], $error->requestIds);
            self::assertSame('req_1', $error->requestId);
        }
    }

    public function testAnErrorWithoutAResponseCarriesTheMetadataOfTheRequestsLastResponse(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            if (++$sent === 1) {
                return self::reply(500, self::answeredHeaders(), '{"status":"internal_server"}');
            }

            throw new TransportFailure('reset');
        });

        try {
            $client->getAccount();
            self::fail('A reset on every retry is an error');
        } catch (ApiConnectionException $error) {
            self::assertSame('req_1', $error->requestId);
            self::assertSame('ray-1', $error->rayId);
            self::assertSame(995, $error->credits);
            self::assertSame(200, $error->rateLimit?->limit);
            self::assertSame(2.0, $error->retryAfter);
        }
    }

    public function testTheMetadataOfAnErrorWithoutAResponseComesFromTheLastResponseAlone(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            return match (++$sent) {
                1 => self::reply(500, self::answeredHeaders(), '{"status":"internal_server"}'),
                2 => self::reply(500, [['Content-Type', 'application/json'], ['X-Request-Id', 'req_2']], '{"status":"internal_server"}'),
                default => throw new TransportFailure('reset'),
            };
        });

        try {
            $client->getAccount();
            self::fail('A reset on every retry is an error');
        } catch (ApiConnectionException $error) {
            self::assertSame('req_2', $error->requestId);
            self::assertNull($error->rayId);
            self::assertNull($error->credits);
            self::assertNull($error->rateLimit);
            self::assertNull($error->retryAfter);
        }
    }

    public function testADeadlineAfterAnAnsweredAttemptCarriesItsMetadata(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $sent = 0;
        $client = $this->client(static function () use ($clock, &$sent): Reply {
            if (++$sent === 1) {
                return self::reply(500, self::answeredHeaders(), '{"status":"internal_server"}');
            }
            $clock->sleep(1.0);

            throw new TransportFailure('reset');
        }, clock: $clock);

        try {
            $client->getAccount(deadline: 2);
            self::fail('The deadline ends the call');
        } catch (ApiTimeoutException $error) {
            self::assertSame('req_1', $error->requestId);
            self::assertSame('ray-1', $error->rayId);
            self::assertSame(995, $error->credits);
        }
    }

    public function testAWaitTimeoutAfterAnAnsweredPollAttemptCarriesThatPollsMetadata(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $sent = 0;
        $client = $this->client(static function () use ($clock, &$sent): Reply {
            if (++$sent === 1) {
                return self::reply(500, self::answeredHeaders(), '{"status":"internal_server"}');
            }
            $clock->sleep(9.0);

            throw new TransportFailure('reset');
        }, clock: $clock);

        try {
            $client->waitForSearch('s1', waitTimeout: 10);
            self::fail('The wait timeout ends the call');
        } catch (SearchWaitTimeoutException $error) {
            self::assertSame('req_1', $error->requestId);
            self::assertSame('ray-1', $error->rayId);
            self::assertSame(995, $error->credits);
        }
    }

    public function testAWaitTimeoutDuringAPollThatGotNoResponseCarriesNoEarlierPollsMetadata(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $sent = 0;
        $client = $this->client(static function () use ($clock, &$sent): Reply {
            if (++$sent === 1) {
                return self::reply(200, self::answeredHeaders(), '{"id":"s1","status":"running","queries":[]}');
            }
            $clock->sleep(9.0);

            throw new TransportFailure('reset');
        }, clock: $clock);

        try {
            $client->waitForSearch('s1', waitTimeout: 10);
            self::fail('The wait timeout ends the call');
        } catch (SearchWaitTimeoutException $error) {
            self::assertNull($error->requestId);
            self::assertNull($error->rayId);
            self::assertNull($error->credits);
            self::assertNull($error->rateLimit);
        }
    }

    public function testAnUnknownOutcomeWithoutAResponseCarriesTheMetadataOfTheLastResponse(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            if (++$sent === 1) {
                return self::reply(500, self::answeredHeaders(), '{"status":"internal_server"}');
            }

            throw new TransportFailure('reset');
        }, maxRetries: 1);

        try {
            $client->startSearch('one', new SearchOptions(idempotencyKey: 'key-1'));
            self::fail('A reset after a 500 leaves the outcome unknown');
        } catch (SearchOutcomeUnknownException $error) {
            self::assertSame('req_1', $error->requestId);
            self::assertSame('ray-1', $error->rayId);
            self::assertSame(995, $error->credits);
        }
    }

    public function testAPollThatKeepsGetting429WithoutARetryAfterBacksOffLongerEachTime(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $times = [];
        $client = $this->client(static function () use ($clock, &$times): Reply {
            $times[] = $clock->monotonic();

            return self::reply(429, [['Content-Type', 'application/json']], '{"status":"rate_limit_exceeded"}');
        }, clock: $clock);

        try {
            $client->waitForSearch('s1', waitTimeout: 60);
            self::fail('A poll that is always rate limited ends at the wait timeout');
        } catch (RateLimitException|SearchWaitTimeoutException) {
        }

        $gaps = \array_map(static fn (float $later, float $earlier): float => $later - $earlier, \array_slice($times, 1), \array_slice($times, 0, -1));
        self::assertGreaterThan(3, \count($gaps));
        self::assertGreaterThan(\min($gaps), \max($gaps));
        self::assertSame(\max($gaps), \max(\array_slice($gaps, 2)));
    }

    public function testNoJitterIsDrawnForTheAttemptThatEndsTheCall(): void
    {
        $draws = 0;
        $client = $this->client(
            static fn (): Reply => self::reply(503, [['Content-Type', 'application/json']], '{"status":"service_unavailable"}'),
            draw: static function () use (&$draws): float {
                ++$draws;

                return 0.0;
            },
        );

        try {
            $client->getAccount();
            self::fail('Three 503s end the call');
        } catch (ApiException) {
        }

        self::assertSame(2, $draws);
    }

    public function testAPollThatFailsAfterARetriedPostRaisesItsOwnError(): void
    {
        $posts = 0;
        $client = $this->client(static function (Request $request) use (&$posts): Reply {
            if ($request->method === 'POST') {
                if (++$posts === 1) {
                    throw new TransportFailure('reset');
                }

                return self::reply(200, [['Content-Type', 'application/json']], '{"id":"s-1","status":"running","queries":[]}');
            }

            return self::reply(404, [['Content-Type', 'text/html']], '<html>gone</html>');
        });

        try {
            $client->performSearch('one');
            self::fail('A 404 poll is an error');
        } catch (SearchOutcomeUnknownException) {
            self::fail('The search was created, so its outcome is known');
        } catch (ApiException $error) {
            self::assertSame(404, $error->statusCode);
            self::assertFalse($error->retryable);
            self::assertSame('s-1', $error->searchId);
            self::assertStringContainsString('Search s-1 was created. To keep waiting for it, call waitForSearch("s-1"); '."don't perform it again. No request ID;", $error->getMessage());
        }
    }

    public function testATypedNotFoundOfAPollAfterTheSearchWasCreatedHasNoAdviceToWait(): void
    {
        $client = $this->client(static fn (Request $request): Reply => $request->method === 'POST'
            ? self::reply(200, [['Content-Type', 'application/json']], '{"id":"s-1","status":"running","queries":[]}')
            : self::reply(404, [['Content-Type', 'application/json']], '{"status":"not_found"}'));

        try {
            $client->performSearch('one');
            self::fail('A typed 404 poll is an error');
        } catch (NotFoundException $error) {
            self::assertFalse($error->retryable);
            self::assertSame('s-1', $error->searchId);
            self::assertStringNotContainsString('was created', $error->getMessage());
        }
    }

    public function testAPollErrorOfWaitForSearchKeepsTheClassesRetryable(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(503, [['Content-Type', 'application/json']], '{"status":"service_unavailable"}'), maxRetries: 0);

        try {
            $client->waitForSearch('s1');
            self::fail('A 503 poll is an error');
        } catch (ApiException $error) {
            self::assertTrue($error->retryable);
            self::assertStringNotContainsString('was created', $error->getMessage());
        }
    }

    public function testAPollsRunOf429sRestartsAfterAnotherResponse(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $times = [];
        $client = $this->client(static function () use ($clock, &$times): Reply {
            $times[] = $clock->monotonic();
            $json = [['Content-Type', 'application/json']];

            return match (\count($times)) {
                1, 3 => self::reply(429, $json, '{"status":"rate_limit_exceeded"}'),
                2 => self::reply(500, $json, '{"status":"internal_server"}'),
                default => self::reply(200, $json, '{"id":"s-1","status":"success","queries":[]}'),
            };
        }, clock: $clock);

        $client->waitForSearch('s1');

        self::assertSame([0.5, 0.5, 0.5], \array_map(static fn (float $later, float $earlier): float => \round($later - $earlier, 2), \array_slice($times, 1), \array_slice($times, 0, -1)));
    }

    public function testAPollsRateLimitDoesNotAdvanceTheBackoffOfALater500(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $times = [];
        $client = $this->client(static function (Request $request) use ($clock, &$times): Reply {
            $times[] = $clock->monotonic();
            $step = \count($times);
            $json = [['Content-Type', 'application/json']];
            if ($request->method === 'POST') {
                return self::reply(200, $json, '{"id":"s-1","status":"running","queries":[]}');
            }
            if ($step === 2) {
                return self::reply(429, [...$json, ['Retry-After', '0']], '{"status":"rate_limit_exceeded"}');
            }
            if ($step === 3) {
                return self::reply(500, $json, '{"status":"internal_server"}');
            }

            return self::reply(200, $json, '{"id":"s-1","status":"success","queries":[]}');
        }, clock: $clock);

        $client->performSearch('one');

        $gap = \array_map(static fn (float $later, float $earlier): float => $later - $earlier, \array_slice($times, 3, 1), \array_slice($times, 2, 1));

        self::assertSame([0.5], \array_map(static fn (float $seconds): float => \round($seconds, 2), $gap));
    }

    public function testTheGetThatConfirmsADeleteFollowsTheGetRetryPolicy(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $calls = [];
        $client = $this->client(static function (Request $request) use (&$calls): Reply {
            $calls[] = $request->method;
            $json = [['Content-Type', 'application/json']];
            if ($request->method === 'DELETE') {
                if (\count($calls) === 1) {
                    throw new TransportFailure('reset');
                }

                return self::reply(404, $json, '{"status":"not_found"}');
            }
            if (\count(\array_keys($calls, 'GET', true)) === 1) {
                return self::reply(500, $json, '{"status":"internal_server"}');
            }

            return self::reply(200, $json, '{"id":"s-1","status":"success","deleted":true}');
        }, clock: $clock);

        $client->deleteSearch('s1');

        self::assertSame(['DELETE', 'DELETE', 'GET', 'GET'], $calls);
    }

    public function testTheErrorsKeepTheStatusOfTheResponse(): void
    {
        $validation = $this->client(static fn (): Reply => self::reply(400, [['Content-Type', 'application/json']], '{"status":"validation","message":"bad","errors":[]}'), maxRetries: 0);
        $limited = $this->client(static fn (): Reply => self::reply(503, [['Content-Type', 'application/json']], '{"status":"rate_limit_exceeded"}'), maxRetries: 0);
        $notAllowed = $this->client(static fn (): Reply => self::reply(400, [['Content-Type', 'application/json'], ['Allow', 'GET']], '{"status":"method_not_allowed"}'), maxRetries: 0);

        try {
            $validation->getAccount();
            self::fail('A validation error is raised');
        } catch (ValidationException $error) {
            self::assertSame(400, $error->statusCode);
        }

        try {
            $limited->getAccount();
            self::fail('A rate limit error is raised');
        } catch (RateLimitException $error) {
            self::assertSame(503, $error->statusCode);
        }

        try {
            $notAllowed->getAccount();
            self::fail('A method-not-allowed error is raised');
        } catch (MethodNotAllowedException $error) {
            self::assertSame(400, $error->statusCode);
            self::assertSame('GET', $error->allow);
        }
    }

    public function testAWaitTimeoutThatIsNotAFiniteNonNegativeNumberIsRefusedBeforeAnythingIsSent(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            ++$sent;

            return self::reply(200, [], '{}');
        });

        foreach ([NAN, INF, -1] as $bad) {
            foreach ([
                static fn () => $client->performSearch('a', waitTimeout: $bad),
                static fn () => $client->waitForSearch('s1', waitTimeout: $bad),
            ] as $call) {
                try {
                    $call();
                    self::fail('A bad waitTimeout is refused');
                } catch (InvalidArgumentException $error) {
                    self::assertSame('waitTimeout', $error->argument);
                }
            }
        }
        self::assertSame(0, $sent);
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

    public function testAPointInTimeKeepsItsFractionOfASecondAtTheSizeOfAUnixTime(): void
    {
        $deadlines = new Deadlines(new VirtualClock(1_796_126_400.0));

        self::assertSame(0.3, $deadlines->seconds(new \DateTimeImmutable('@1796126400.300000')));
        self::assertSame(0.0, $deadlines->seconds(new \DateTimeImmutable('@1796126399')));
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

    public function testASleepThatReturnsLatePastTheWaitTimeoutStillRaisesTheRateLimit(): void
    {
        $clock = new VirtualClock(1_796_126_400.0, sleepOverrun: 0.005);
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            ++$sent;

            return self::reply(429, [['Content-Type', 'application/json'], ['Retry-After', '10']], '{"status":429,"type":"rate_limit_exceeded"}');
        }, clock: $clock, draw: static fn (): float => 0.5);

        try {
            $client->performSearch(['one'], waitTimeout: 10.502);
            self::fail('The 429 outlasts the wait timeout');
        } catch (RateLimitException) {
            self::assertSame(1, $sent);
        }
    }

    public function testAZeroWaitTimeoutSendsOnePollAndRaisesWhileTheSearchRuns(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            ++$sent;

            return self::reply(200, [['Content-Type', 'application/json'], ['X-Request-Id', 'req_1']], '{"id":"s1","status":"running","queries":[]}');
        });

        try {
            $client->waitForSearch('s1', waitTimeout: 0);
            self::fail('A running search outlasts a zero wait timeout');
        } catch (SearchWaitTimeoutException $error) {
            self::assertSame(1, $sent);
            self::assertSame('req_1', $error->requestId);
            self::assertSame('s1', $error->lastSearch?->id);
        }
    }

    public function testAZeroWaitTimeoutReturnsTheSearchOfItsOnePollWhenComplete(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            ++$sent;

            return self::reply(200, [['Content-Type', 'application/json']], '{"id":"s1","status":"success","queries":[]}');
        });

        self::assertTrue($client->waitForSearch('s1', waitTimeout: 0)->isComplete());
        self::assertSame(1, $sent);
    }

    public function testAPollWithABodyThatIsNotJsonIsAnUnexpectedResponse(): void
    {
        $client = $this->client(static fn (): Reply => self::reply(200, [['Content-Type', 'text/html']], '<html>'), maxRetries: 0);

        try {
            $client->waitForSearch('9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba');
            self::fail('A non-JSON poll is an error');
        } catch (UnexpectedResponseException $error) {
            self::assertNull($error->idempotencyKey);
            self::assertSame('9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba', $error->searchId);
        }
    }

    public function testAMalformedPollAfterAKeyedPostCarriesTheKey(): void
    {
        $calls = 0;
        $client = $this->client(static function () use (&$calls): Reply {
            if (++$calls === 1) {
                return self::reply(200, [['Content-Type', 'application/json']], '{"id":"s-1","status":"running","queries":[]}');
            }

            return self::reply(200, [['Content-Type', 'text/html']], '<html>');
        }, maxRetries: 0);

        try {
            $client->performSearch('one', new SearchOptions(idempotencyKey: 'key-1'));
            self::fail('A non-JSON poll is an error');
        } catch (UnexpectedResponseException $error) {
            self::assertSame('key-1', $error->idempotencyKey);
            self::assertSame('s-1', $error->searchId);
        }
    }

    public function testAReplayedRunningPollKeepsTheReplayMetadataOnATimeout(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $calls = 0;
        $client = $this->client(static function (Request $request) use (&$calls): Reply {
            ++$calls;

            return $request->method === 'POST'
                ? self::reply(200, [['Content-Type', 'application/json'], ['Idempotent-Replayed', 'true']], '{"id":"s-1","status":"running","queries":[]}')
                : self::reply(200, [['Content-Type', 'application/json']], '{"id":"s-1","status":"running","queries":[]}');
        }, maxRetries: 0, clock: $clock);

        try {
            $client->performSearch('one', new SearchOptions(idempotencyKey: 'key-1'), waitTimeout: 6);
            self::fail('A running search outlasts the wait timeout');
        } catch (SearchWaitTimeoutException $error) {
            $lastSearch = $error->lastSearch;
            self::assertNotNull($lastSearch);
            $meta = $lastSearch->meta;
            self::assertNotNull($meta);
            self::assertSame('key-1', $meta->idempotencyKey);
            self::assertTrue($meta->replayed);
        }
    }

    public function testABodyReadFailureKeepsTheTransportCause(): void
    {
        $body = new class implements BodyStream {
            #[\Override]
            public function read(): ?string
            {
                throw new BodyFailure('The response body broke: reset', false, new \RuntimeException('reset'));
            }

            #[\Override]
            public function close(): void {}
        };
        $client = $this->client(static fn (): Reply => new Reply(200, [['Content-Type', 'application/json']], $body), maxRetries: 0);

        try {
            $client->getAccount();
            self::fail('A broken body is a connection error');
        } catch (ApiConnectionException $error) {
            $cause = $error->getPrevious();

            self::assertNotNull($cause);
            self::assertStringContainsString('RuntimeException: reset', $cause->getMessage());
            self::assertStringNotContainsString('BodyFailure', $cause->getMessage());
        }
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
        self::assertSame("\u{FEFF}blocked", Messages::excerpt("\xEF\xBB\xBFblocked"));
    }

    public function testAConflictSleepThatReturnsLatePastTheWaitTimeoutKeepsThe409MessageAndSendsNoSecondPost(): void
    {
        $clock = new VirtualClock(1_796_126_400.0, sleepOverrun: 20.0);
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            ++$sent;

            return self::reply(409, [['Content-Type', 'application/json'], ['Retry-After', '1']], '{"status":"idempotency_key_in_progress"}');
        }, clock: $clock);

        try {
            $client->performSearch('one', waitTimeout: 5);
            self::fail('The late sleep ends the call');
        } catch (SearchOutcomeUnknownException $error) {
            self::assertSame(1, $sent);
            self::assertSame(1, $error->attempts);
            self::assertStringContainsString('another request is still using the idempotency key', $error->getMessage());
            self::assertStringContainsString('6 minutes', $error->getMessage());
        }
    }

    public function testAConflictSleepThatReturnsLatePastTheStartSearchBudgetSendsNoSecondPost(): void
    {
        $clock = new VirtualClock(1_796_126_400.0, sleepOverrun: 20.0);
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            ++$sent;

            return self::reply(409, [['Content-Type', 'application/json'], ['Retry-After', '1']], '{"status":"idempotency_key_in_progress"}');
        }, clock: $clock);

        try {
            $client->startSearch('one', new SearchOptions(idempotencyKey: 'key-1'));
            self::fail('The late sleep ends the call');
        } catch (SearchOutcomeUnknownException $error) {
            self::assertSame(1, $sent);
            self::assertSame(1, $error->attempts);
            self::assertStringContainsString('another request is still using the idempotency key', $error->getMessage());
            self::assertStringContainsString('6 minutes', $error->getMessage());
        }
    }

    public function testATypedConflictFollowedByALostResponseKeepsThe409Message(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            if (++$sent === 1) {
                return self::reply(409, [['Content-Type', 'application/json'], ['Retry-After', '1']], '{"status":"idempotency_key_in_progress"}');
            }

            throw new TransportFailure('reset');
        }, maxRetries: 0);

        try {
            $client->startSearch('one', new SearchOptions(idempotencyKey: 'key-1'));
            self::fail('The lost response ends the call');
        } catch (SearchOutcomeUnknownException $error) {
            self::assertSame(2, $sent);
            self::assertSame(2, $error->attempts);
            self::assertStringContainsString('another request is still using the idempotency key', $error->getMessage());
            self::assertStringContainsString('6 minutes', $error->getMessage());
        }
    }

    public function testAWaitForSearchWhoseDeadlineAlreadyPassedSendsNothingAndEndsWithNotSent(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            ++$sent;

            return self::reply(200, [['Content-Type', 'application/json']], '{"id":"s1","status":"success","queries":[]}');
        });

        try {
            $client->waitForSearch('s1', deadline: 0);
            self::fail('The deadline had already passed');
        } catch (SearchWaitTimeoutException $error) {
            self::assertSame(0, $sent);
            self::assertNull($error->requestId);
            self::assertNull($error->lastSearch);
            self::assertSame('s1', $error->searchId);
            self::assertStringContainsString(
                'No request was sent, GET /search/s1.',
                $error->getMessage(),
            );
            self::assertStringNotContainsString('No response', $error->getMessage());
        }
    }

    public function testAStatusInTheSixHundredsIsNotRetriedOrRetryable(): void
    {
        $sent = 0;
        $client = $this->client(static function () use (&$sent): Reply {
            ++$sent;

            return self::reply(600, [['Content-Type', 'text/plain']], 'unknown');
        });

        try {
            $client->startSearch('one', new SearchOptions(idempotencyKey: 'key-1'));
            self::fail('A 600 is an error');
        } catch (ApiException $error) {
            self::assertSame(600, $error->statusCode);
            self::assertFalse($error->retryable);
            self::assertSame(1, $sent);
            self::assertSame('unknown', $error->bodyExcerpt);
        }
    }

    /**
     * @param \Closure(Request): Reply $script
     * @param null|\Closure(): float $draw
     */
    private function client(\Closure $script, int $maxRetries = 2, ?VirtualClock $clock = null, ?\Closure $draw = null): AlsoAskedClient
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

        return ClientFactory::create($config, $transport, new Seams($clock ?? new VirtualClock(1_796_126_400.0), $draw ?? static fn (): float => 0.0));
    }

    /**
     * The headers of an answered attempt: every ID and limit, and a `Retry-After`.
     *
     * @return list<array{string, string}>
     */
    private static function answeredHeaders(): array
    {
        return [
            ['Content-Type', 'application/json'],
            ['X-Request-Id', 'req_1'],
            ['CF-Ray', 'ray-1'],
            ['X-AlsoAsked-Credits', '995'],
            ['X-RateLimit-Limit', '200'],
            ['X-RateLimit-Remaining', '199'],
            ['X-RateLimit-Reset', '1796126700'],
            ['Retry-After', '2'],
        ];
    }

    /**
     * @param list<array{string, string}> $headers
     */
    private static function reply(int $status, array $headers, string $body): Reply
    {
        return new Reply($status, $headers, new ScriptedBody($body === '' ? [] : [$body]));
    }
}
