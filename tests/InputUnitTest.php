<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Enum\Language;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Error\ErrorContext;
use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\GzipBody;
use AlsoAsked\Api\Internal\Http\Request as HttpRequest;
use AlsoAsked\Api\Internal\Http\Transport\GuzzleTransfer;
use AlsoAsked\Api\Internal\Http\Transport\GuzzleTransport;
use AlsoAsked\Api\Internal\Operation\Arguments;
use AlsoAsked\Api\Internal\Operation\CallOptions;
use AlsoAsked\Api\Internal\Operation\SearchRequest;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Time\Deadlines;
use AlsoAsked\Api\Internal\Time\SystemClock;
use AlsoAsked\Api\Internal\Tuning;
use AlsoAsked\Api\Model\Coordinates;
use AlsoAsked\Api\SearchInputs;
use AlsoAsked\Api\SearchOptions;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * The checked arguments and options, the gzip decoder and the Guzzle transfer state, each on its own.
 *
 * @internal
 */
#[CoversClass(Arguments::class)]
#[CoversClass(CallOptions::class)]
#[CoversClass(Config::class)]
#[CoversClass(Deadlines::class)]
#[CoversClass(GuzzleTransfer::class)]
#[CoversClass(GzipBody::class)]
#[CoversClass(SearchRequest::class)]
final class InputUnitTest extends TestCase
{
    public function testASearchIdMustBeSafeInAPath(): void
    {
        self::assertSame('9J1VrsN0', Arguments::searchId('9J1VrsN0'));
        foreach (['', 'a/b', 'a b', 'é'] as $bad) {
            try {
                Arguments::searchId($bad);
                self::fail("{$bad} should be refused");
            } catch (InvalidArgumentException $error) {
                self::assertSame('searchId', $error->argument);
            }
        }
    }

    public function testAnIdempotencyKeyIsVisibleAscii(): void
    {
        self::assertSame('my-key_1', Arguments::idempotencyKey('my-key_1'));
        foreach (['', 'a b', 'a"b', 'a,b', 'a\b', "a\nb", \str_repeat('k', 256)] as $bad) {
            $this->expectKeyRefused($bad);
        }
    }

    public function testASearchRequestIsCheckedWhenItIsMade(): void
    {
        $seams = new Seams(new VirtualClock(1.0), null, static fn (): string => 'made-key');

        $request = SearchRequest::create('beans', null, $seams);
        self::assertSame(['beans'], $request->terms);
        self::assertSame('made-key', $request->key);
        self::assertSame(1, $request->termCount());
        self::assertSame(['terms' => ['beans']], $request->body());
        self::assertSame('own', SearchRequest::create(['a', 'b'], new SearchOptions(idempotencyKey: 'own'), $seams)->key);

        foreach ([[], ['a' => 'x'], [1], "\xFF", ["a\xFF"]] as $terms) {
            $this->expectRefused(static fn () => SearchRequest::create($terms, null, $seams), 'terms');
        }
        $this->expectRefused(static fn () => SearchRequest::create('a', new SearchOptions(idempotencyKey: 'a b'), $seams), 'idempotencyKey');
        $this->expectRefused(static fn () => SearchRequest::create('a', new SearchOptions(coordinates: new Coordinates(NAN, 1.0)), $seams), 'coordinates');
        $this->expectRefused(static fn () => SearchRequest::create('a', new SearchOptions(language: "e\xFF"), $seams), 'language');
        $this->expectRefused(static fn () => SearchRequest::create('a', new SearchOptions(region: "u\xFF"), $seams), 'region');
    }

    public function testTheBodyHoldsOnlyTheOptionsThatWereSetInTheApisOrder(): void
    {
        $seams = new Seams(new VirtualClock(1.0));
        $options = new SearchOptions(Language::En, 'gb', 2, false, true, new Coordinates(51.5, 0.0));

        $body = SearchRequest::create(['a'], $options, $seams)->body();

        self::assertSame(['terms', 'language', 'region', 'depth', 'fresh', 'notify_webhooks', 'latitude', 'longitude'], \array_keys($body));
        self::assertSame(['terms' => ['a'], 'language' => 'en', 'region' => 'gb', 'depth' => 2, 'fresh' => false, 'notify_webhooks' => true, 'latitude' => 51.5, 'longitude' => 0.0], $body);
        self::assertSame(['terms' => ['a'], 'depth' => 1], SearchRequest::create(['a'], new SearchOptions(depth: 1), $seams)->body());
    }

    public function testTheOptionsOfARequestKeepEveryOptionButTheKey(): void
    {
        $seams = new Seams(new VirtualClock(1.0));
        $constructor = (new \ReflectionClass(SearchOptions::class))->getConstructor();
        self::assertNotNull($constructor);
        $values = [
            'language' => 'xx',
            'region' => 'yy',
            'depth' => 3,
            'fresh' => true,
            'notifyWebhooks' => false,
            'coordinates' => new Coordinates(1.5, 2.5),
            'idempotencyKey' => 'the-key',
        ];
        $names = \array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $constructor->getParameters());
        self::assertEqualsCanonicalizing($names, \array_keys($values), 'A new SearchOptions parameter needs a value here, and a place in SearchRequest::withoutKey()');

        $kept = SearchRequest::create('a', new SearchOptions(...$values), $seams)->options;

        self::assertNotNull($kept);
        foreach ($values as $name => $value) {
            self::assertSame($name === 'idempotencyKey' ? null : $value, $kept->{$name}, $name);
        }
        self::assertNull(SearchRequest::create('a', null, $seams)->options);
    }

    public function testTheOptionsOfAClientAreChecked(): void
    {
        $make = static fn (string $key = 'aa-sandbox-k', ?Environment $environment = null, ?string $baseUrl = null, float|int|null $timeout = null, int $retries = 2, float|int $wait = 60, ?string $suffix = null): Config => new Config($key, $environment, $baseUrl, new Tuning($timeout, $retries, $wait, $suffix));

        self::assertSame(Environment::Sandbox, $make()->environment);
        self::assertSame('https://sandbox.alsoaskedapi.com/v1.1', $make()->baseUrl);
        self::assertSame('https://alsoaskedapi.com/v1.1', $make('aa-live-k')->baseUrl);
        self::assertSame('http://localhost:8080/v1.1', $make('custom', null, 'http://localhost:8080/v1.1/')->baseUrl);
        self::assertSame('https://example.test/v1.1/foo.bar', $make('custom', null, 'https://example.test/v1.1/foo.bar')->baseUrl);
        self::assertSame(Environment::Sandbox, $make('custom', Environment::Sandbox, 'http://[::1]/v1.1')->environment);
        self::assertSame(5.0, $make(timeout: 5)->requestTimeout);
        self::assertStringEndsWith(' (PHP/'.PHP_VERSION.') extra', $make(suffix: 'extra')->userAgent);
        self::assertSame('aa-sandbox-k', $make()->apiKey());

        $refused = 0;
        $cases = [
            static fn () => $make(''),
            static fn () => $make("aa-sandbox-k\n"),
            static fn () => $make(timeout: -1),
            static fn () => $make(retries: -1),
            static fn () => $make(wait: INF),
            static fn () => $make(suffix: "a\nb"),
            static fn () => $make(suffix: 'my-app/é1.0'),
            static fn () => $make("aa-sandbox-k\u{e9}"),
            static fn () => $make("aa-sandbox-k\u{ff10}"),
            static fn () => $make(timeout: 0),
            static fn () => $make('aa-live-k', Environment::Sandbox),
            static fn () => $make('custom'),
            static fn () => $make('custom', Environment::Sandbox),
            static fn () => $make(baseUrl: ' '),
            static fn () => $make(baseUrl: 'http://:80/x'),
            static fn () => $make(baseUrl: 'ftp://example.test/v1.1'),
            static fn () => $make(baseUrl: 'https://example.test'),
            static fn () => $make(baseUrl: 'http://example.test/v1.1'),
            static fn () => $make(baseUrl: 'http://10.0.0.1/v1.1'),
            static fn () => $make(baseUrl: 'https://example.test/v1.1?x=1'),
            static fn () => $make(baseUrl: 'https://example.test/v1.1#top'),
            static fn () => $make(baseUrl: 'https://user:pass@example.test/v1.1'),
            static fn () => $make(baseUrl: 'http://[fe80::1]/v1.1'),
            static fn () => $make(baseUrl: 'http://nonsense host/v1.1'),
            static fn () => $make('custom', null, ' http://localhost:8080/v1.1/ '),
            static fn () => $make(baseUrl: 'https://example.test/v1.1//'),
            static fn () => $make(baseUrl: 'https://example.test/v1'),
            static fn () => $make(baseUrl: 'https://example.test/v1.1/../account'),
            static fn () => $make(baseUrl: 'https://example.test/v1.1/./gateway'),
            static fn () => $make(baseUrl: 'https://example.test/v1.1/%2e%2e/account'),
            static fn () => $make(baseUrl: 'https://example.test/v1.1/%2E/gateway'),
            static fn () => $make(baseUrl: 'https://example.test/v1.1/%2e.'),
            static fn () => $make(baseUrl: 'https://example.test/v1.1\gateway'),
            static fn () => $make(baseUrl: 'https://example.test/v1.1/gate\way'),
            static fn () => $make(baseUrl: "https://example.test/v1\t.1"),
            static fn () => $make(baseUrl: 'https://example.test/v1.1/inner space'),
            static fn () => $make(baseUrl: "https://example.test/v1.1/\x01control"),
            static fn () => $make(baseUrl: "https://example.test/v1.1/\u{00A0}"),
            static fn () => $make(baseUrl: 'https://example.test:0/v1.1'),
            static fn () => $make(baseUrl: 'https://example.test:/v1.1'),
            static fn () => $make(baseUrl: 'http://127.0.0.1:/v1.1'),
            static fn () => $make(baseUrl: 'http://127.0.0.1.example.test/v1.1'),
        ];
        foreach ($cases as $case) {
            try {
                $case();
                self::fail('The options should be refused');
            } catch (ConfigurationException) {
                ++$refused;
            }
        }
        self::assertSame(\count($cases), $refused);
    }

    public function testTheEnvironmentIsReadFromTheProcessAndTheSuperglobals(): void
    {
        \putenv('ALSOASKED_UNIT_TEST_VAR=from-getenv');
        \putenv('ALSOASKED_UNIT_TEST_ENV');
        \putenv('ALSOASKED_UNIT_TEST_PRECEDENCE');
        $_SERVER['ALSOASKED_UNIT_TEST_SERVER'] = 'from-server';
        $_SERVER['ALSOASKED_UNIT_TEST_NUMBER'] = 5;
        $_ENV['ALSOASKED_UNIT_TEST_ENV_VAR'] = 'from-env';
        $_ENV['ALSOASKED_UNIT_TEST_ENV_NUMBER'] = 5;
        $_ENV['ALSOASKED_UNIT_TEST_PRECEDENCE'] = 'from-env';
        $_SERVER['ALSOASKED_UNIT_TEST_PRECEDENCE'] = 'from-server';

        try {
            self::assertSame('from-getenv', Config::environmentVariable('ALSOASKED_UNIT_TEST_VAR'));
            self::assertSame('from-server', Config::environmentVariable('ALSOASKED_UNIT_TEST_SERVER'));
            self::assertSame('from-env', Config::environmentVariable('ALSOASKED_UNIT_TEST_ENV_VAR'));
            self::assertSame('from-env', Config::environmentVariable('ALSOASKED_UNIT_TEST_PRECEDENCE'));
            self::assertNull(Config::environmentVariable('ALSOASKED_UNIT_TEST_NUMBER'));
            self::assertNull(Config::environmentVariable('ALSOASKED_UNIT_TEST_ENV_NUMBER'));
            self::assertNull(Config::environmentVariable('ALSOASKED_UNIT_TEST_MISSING'));
            \putenv('ALSOASKED_UNIT_TEST_PRECEDENCE=from-getenv');
            self::assertSame('from-getenv', Config::environmentVariable('ALSOASKED_UNIT_TEST_PRECEDENCE'));
        } finally {
            \putenv('ALSOASKED_UNIT_TEST_VAR');
            \putenv('ALSOASKED_UNIT_TEST_ENV');
            \putenv('ALSOASKED_UNIT_TEST_PRECEDENCE');
            unset(
                $_SERVER['ALSOASKED_UNIT_TEST_SERVER'],
                $_SERVER['ALSOASKED_UNIT_TEST_NUMBER'],
                $_SERVER['ALSOASKED_UNIT_TEST_PRECEDENCE'],
                $_ENV['ALSOASKED_UNIT_TEST_ENV_VAR'],
                $_ENV['ALSOASKED_UNIT_TEST_ENV_NUMBER'],
                $_ENV['ALSOASKED_UNIT_TEST_PRECEDENCE'],
            );
        }
    }

    public function testGzipIsDecodedOnlyWhenTheBodyIsGzip(): void
    {
        $gzip = \gzencode('{"a":1}');
        self::assertIsString($gzip);
        $decoder = new GzipBody(true);

        $out = $decoder->feed(\substr($gzip, 0, 1)).$decoder->feed(\substr($gzip, 1, 9)).$decoder->feed(\substr($gzip, 10)).$decoder->finish();

        self::assertSame('{"a":1}', $out);
        $plain = new GzipBody(true);
        self::assertSame('', $plain->feed('{'));
        self::assertSame('{}', $plain->feed('}'));
        self::assertSame('', $plain->finish());
        $short = new GzipBody(true);
        self::assertSame('', $short->feed('x'));
        self::assertSame('x', $short->finish());
        $identity = new GzipBody(false);
        self::assertSame("\x1f\x8bnot", $identity->feed("\x1f\x8bnot"));
    }

    public function testBrokenGzipIsAFailure(): void
    {
        $corrupt = new GzipBody(true);

        try {
            $corrupt->feed("\x1f\x8bnot a gzip stream");
            self::fail('A corrupt body should fail');
        } catch (BodyFailure $failure) {
            self::assertSame('The gzip body is corrupt', $failure->getMessage());
        }

        $gzip = \gzencode(\str_repeat('x', 100));
        self::assertIsString($gzip);
        $cut = new GzipBody(true);
        $cut->feed(\substr($gzip, 0, 20));

        try {
            $cut->finish();
            self::fail('A cut stream should fail');
        } catch (BodyFailure $failure) {
            self::assertStringContainsString('before its end-of-stream marker', $failure->getMessage());
        }
    }

    public function testConcatenatedGzipMembersDecodeAndTrailingBytesAreIgnored(): void
    {
        $first = \gzencode('{"a":1}');
        $second = \gzencode('{"b":2}');
        self::assertIsString($first);
        self::assertIsString($second);

        $decoder = new GzipBody(true);
        $out = '';
        foreach (\str_split($first.$second, 5) as $chunk) {
            $out .= $decoder->feed($chunk);
        }
        self::assertSame('{"a":1}{"b":2}', $out.$decoder->finish());

        $trailing = new GzipBody(true);
        $out = '';
        foreach (\str_split($first."\x00\x00\x00", 7) as $chunk) {
            $out .= $trailing->feed($chunk);
        }
        self::assertSame('{"a":1}', $out.$trailing->finish());

        $cut = new GzipBody(true);
        $cut->feed($first.\substr($second, 0, -6));

        try {
            $cut->finish();
            self::fail('A cut second gzip member should fail');
        } catch (BodyFailure $failure) {
            self::assertStringContainsString('before its end-of-stream marker', $failure->getMessage());
        }
    }

    public function testAGuzzleTransferStopsWhenNoHeadersOrBytesComeInTime(): void
    {
        $clock = new VirtualClock(1.0);
        $transfer = new GuzzleTransfer($clock, 10.0, 6.0);

        self::assertFalse($transfer->shouldStop(0));
        $clock->sleep(8.0);
        self::assertFalse($transfer->shouldStop(0));
        self::assertNull($transfer->captured());
        $clock->sleep(2.5);
        self::assertTrue($transfer->shouldStop(0));
        self::assertTrue($transfer->timedOut(new \RuntimeException('reset')));

        $second = new GuzzleTransfer($clock, 10.0, 6.0);
        $second->headersArrived(new Response(200));
        self::assertNotNull($second->captured());
        self::assertFalse($second->shouldStop(100));
        $clock->sleep(4.5);
        self::assertFalse($second->shouldStop(100));
        $clock->sleep(2.0);
        self::assertTrue($second->shouldStop(100));
        self::assertFalse((new GuzzleTransfer($clock, 10.0, 6.0))->timedOut(new \RuntimeException('reset')));
        self::assertTrue((new GuzzleTransfer($clock, 10.0, 6.0))->timedOut(new \RuntimeException('Operation timed out')));
    }

    public function testAWaitTimeoutMustBeAFiniteNumberOfAtLeastZero(): void
    {
        $deadlines = new Deadlines(new VirtualClock(1.0));

        self::assertSame(0.0, $deadlines->waitSeconds(0));
        self::assertSame(2.5, $deadlines->waitSeconds(2.5));
        foreach ([NAN, INF, -1, -0.5] as $bad) {
            $this->expectRefused(static fn () => $deadlines->waitSeconds($bad), 'waitTimeout');
        }
    }

    public function testAnInjectedGuzzleClientIsNotAskedToStream(): void
    {
        /** @var \ArrayObject<string, mixed> $seen */
        $seen = new \ArrayObject();
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{}'), new Response(200, [], '{}'), new Response(200, [], '{}')]));
        $stack->unshift(static fn (callable $next): callable => static function (RequestInterface $request, array $options) use ($next, $seen) {
            $seen->exchangeArray($options);

            return $next($request, $options);
        });
        $request = new HttpRequest('GET', 'http://127.0.0.1/v1.1/account', [], null, 5.0, 5.0, null);
        $guzzle8 = (int) \constant(GuzzleClient::class.'::MAJOR_VERSION') >= 8;

        (new GuzzleTransport(new GuzzleClient(['handler' => $stack]), null, new SystemClock()))->send($request);
        $unknown = $seen->getArrayCopy();
        self::assertArrayNotHasKey('stream', $unknown);
        self::assertFalse($unknown['allow_redirects'] ?? null);
        self::assertFalse($unknown['http_errors'] ?? null);
        self::assertFalse($unknown['decode_content'] ?? null);
        self::assertSame(5.0, $unknown['connect_timeout'] ?? null);
        self::assertSame(5.0, $unknown['read_timeout'] ?? null);
        self::assertIsCallable($unknown['on_headers'] ?? null);
        // A client of unknown handler is bounded by the progress callback on Guzzle 8 and by curl options on Guzzle 7.
        self::assertSame($guzzle8, \array_key_exists('progress', $unknown));
        self::assertSame(!$guzzle8 && \extension_loaded('curl'), \array_key_exists('curl', $unknown));

        (new GuzzleTransport(new GuzzleClient(['handler' => $stack]), false, new SystemClock()))->send($request);
        $stream = $seen->getArrayCopy();
        self::assertArrayHasKey('stream', $stream);
        self::assertTrue($stream['stream']);
        self::assertFalse($stream['allow_redirects'] ?? null);
        self::assertFalse($stream['http_errors'] ?? null);
        self::assertFalse($stream['decode_content'] ?? null);
        self::assertSame(5.0, $stream['connect_timeout'] ?? null);
        self::assertSame(5.0, $stream['read_timeout'] ?? null);
        self::assertIsCallable($stream['on_headers'] ?? null);
        self::assertArrayNotHasKey('curl', $stream);

        $bounded = new HttpRequest('GET', 'http://127.0.0.1/v1.1/account', [], null, 5.0, 5.0, 7.0);
        (new GuzzleTransport(new GuzzleClient(['handler' => $stack]), null, new SystemClock()))->send($bounded);
        $total = $seen->getArrayCopy();
        self::assertSame(7.0, $total['timeout'] ?? null);
    }

    public function testTheIdempotencyKeyRetentionIsTwentyFourHours(): void
    {
        $firstSentAt = new \DateTimeImmutable('2026-12-07T10:00:00Z');
        $error = new SearchOutcomeUnknownException(
            'The search outcome is unknown.',
            'key-1',
            new SearchInputs(['a'], null),
            $firstSentAt,
            new ErrorContext(),
        );
        self::assertSame(86_400, $error->retryBefore->getTimestamp() - $firstSentAt->getTimestamp());
        self::assertSame('2026-12-08T10:00:00+00:00', $error->retryBefore->format(DATE_ATOM));
    }

    public function testAGuzzleTransferStopsLaterAsItsLimitGrows(): void
    {
        $stopsAt = static function (float $limit): float {
            $clock = new VirtualClock(1.0);
            $transfer = new GuzzleTransfer($clock, $limit, $limit);
            $elapsed = 0.0;
            while (!$transfer->shouldStop(0)) {
                $clock->sleep(0.005);
                $elapsed += 0.005;
            }

            return $elapsed;
        };

        self::assertGreaterThan($stopsAt(1.0), $stopsAt(2.0));
        self::assertGreaterThan($stopsAt(2.0), $stopsAt(4.0));
    }

    public function testAGuzzleTransferWithASmallLimitIsNotStoppedEarly(): void
    {
        $clock = new VirtualClock(1.0);
        $transfer = new GuzzleTransfer($clock, 0.4, 0.4);

        $clock->sleep(0.19);
        self::assertFalse($transfer->shouldStop(0));
        $clock->sleep(0.02);
        self::assertTrue($transfer->shouldStop(0));
    }

    public function testADelayedHeaderResponseStartsItsBodyClockAtTheHeaders(): void
    {
        $clock = new VirtualClock(1.0);
        $transfer = new GuzzleTransfer($clock, 130.0, 30.0);
        $clock->sleep(40.0);
        $transfer->headersArrived(new Response(200));

        $clock->sleep(8.0);
        self::assertFalse($transfer->shouldStop(0));
        self::assertFalse($transfer->timedOut(new \RuntimeException('reset')));
        $clock->sleep(23.0);
        self::assertTrue($transfer->shouldStop(0));
    }

    public function testBodyProgressResetsTheTimeoutPhase(): void
    {
        $clock = new VirtualClock(1.0);
        $transfer = new GuzzleTransfer($clock, 130.0, 30.0);
        $clock->sleep(40.0);
        $transfer->headersArrived(new Response(200));
        $clock->sleep(20.0);
        self::assertFalse($transfer->shouldStop(10));
        $clock->sleep(20.0);
        self::assertFalse($transfer->shouldStop(10));
        self::assertFalse($transfer->timedOut(new \RuntimeException('reset')));
        $clock->sleep(11.0);
        self::assertTrue($transfer->shouldStop(10));
    }

    public function testPerCallOptionsAreChecked(): void
    {
        $options = CallOptions::create(2.5, 0, 0.0);
        self::assertSame(2.5, $options->limits(new Config('aa-sandbox-k', null, null, new Tuning(null, 2, 60, null)))->requestTimeout);
        self::assertSame(0, $options->limits(new Config('aa-sandbox-k', null, null, new Tuning(null, 2, 60, null)))->maxRetries);

        $cases = [
            'requestTimeout-zero' => [static fn () => CallOptions::create(0, null, null), 'requestTimeout'],
            'requestTimeout-negative' => [static fn () => CallOptions::create(-1, null, null), 'requestTimeout'],
            'requestTimeout-nan' => [static fn () => CallOptions::create(NAN, null, null), 'requestTimeout'],
            'requestTimeout-infinity' => [static fn () => CallOptions::create(INF, null, null), 'requestTimeout'],
            'maxRetries-negative' => [static fn () => CallOptions::create(null, -1, null), 'maxRetries'],
            'maxRetryWait-negative' => [static fn () => CallOptions::create(null, null, -0.5), 'maxRetryWait'],
            'maxRetryWait-nan' => [static fn () => CallOptions::create(null, null, NAN), 'maxRetryWait'],
            'maxRetryWait-infinity' => [static fn () => CallOptions::create(null, null, INF), 'maxRetryWait'],
        ];

        foreach ($cases as $name => [$make, $argument]) {
            try {
                $make();
                self::fail("{$name} must be refused");
            } catch (InvalidArgumentException $error) {
                self::assertSame($argument, $error->argument);
            }
        }
    }

    public function testTheLogOptionRedactsTheApiKey(): void
    {
        $messages = [];
        $config = new Config('aa-sandbox-k', null, null, new Tuning(null, 2, 60, null, static function (string $message) use (&$messages): void {
            $messages[] = $message;
        }));
        $config->log('request failed with aa-sandbox-k in the body');

        self::assertSame(['request failed with [redacted] in the body'], $messages);
    }

    /**
     * @param \Closure(): mixed $make
     */
    private function expectRefused(\Closure $make, string $argument): void
    {
        try {
            $make();
            self::fail("{$argument} should be refused");
        } catch (InvalidArgumentException $error) {
            self::assertSame($argument, $error->argument);
        }
    }

    private function expectKeyRefused(string $key): void
    {
        $this->expectRefused(static fn () => Arguments::idempotencyKey($key), 'idempotencyKey');
    }
}
