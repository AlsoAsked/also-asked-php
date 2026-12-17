<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Internal\Http\BodyFailure;
use AlsoAsked\Api\Internal\Http\BodyReader;
use AlsoAsked\Api\Internal\Http\BodyReadFailure;
use AlsoAsked\Api\Internal\Http\BodyStream;
use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Response;
use AlsoAsked\Api\Internal\Time\CallBounds;
use AlsoAsked\Api\Internal\Time\Deadline;
use AlsoAsked\Api\Tests\Conformance\ScriptedBody;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The body failures and the date rules the scenarios don't reach.
 *
 * @internal
 */
#[CoversClass(BodyReader::class)]
#[CoversClass(Response::class)]
final class BodyReaderTest extends TestCase
{
    public function testAGapLongerThanTheInactivityLimitIsATimeout(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $body = new class($clock) implements BodyStream {
            private int $reads = 0;

            public function __construct(private readonly VirtualClock $clock) {}

            #[\Override]
            public function read(): ?string
            {
                $this->clock->sleep(40);

                return ++$this->reads > 3 ? null : 'x';
            }

            #[\Override]
            public function close(): void {}
        };

        $failure = $this->failureOf(new BodyReader($clock, 30.0, $clock), new Reply(200, [], $body), []);

        self::assertTrue($failure->timedOut);
        self::assertStringContainsString('No body bytes arrived for 30', $failure->getPrevious()?->getMessage() ?? '');
    }

    public function testALateEndOfBodyIsATimeout(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $body = new class($clock) implements BodyStream {
            public function __construct(private readonly VirtualClock $clock) {}

            #[\Override]
            public function read(): ?string
            {
                $this->clock->sleep(45);

                return null;
            }

            #[\Override]
            public function close(): void {}
        };

        $failure = $this->failureOf(new BodyReader($clock, 30.0, $clock), new Reply(200, [], $body), []);

        self::assertTrue($failure->timedOut);
        self::assertStringContainsString('No body bytes arrived for 30', $failure->getPrevious()?->getMessage() ?? '');
    }

    public function testABodyStillCarryingAContentEncodingIsReported(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $response = (new BodyReader($clock, 30.0, $clock))->read(new Reply(200, [['Content-Encoding', 'br']], new ScriptedBody(['garbage'])), CallBounds::of());

        self::assertSame('garbage', $response->body);
        self::assertSame('br', $response->unsupportedEncoding);
    }

    public function testAnEmptyBodyStaysEmptyWhateverItsEncoding(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $response = (new BodyReader($clock, 30.0, $clock))->read(new Reply(204, [['Content-Encoding', 'gzip']], new ScriptedBody([])), CallBounds::of());

        self::assertSame('', $response->body);
        self::assertNull($response->unsupportedEncoding);
    }

    public function testABodyShorterThanItsLengthIsCut(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $reply = new Reply(200, [['Content-Length', '10']], new ScriptedBody(['short']));

        $failure = $this->failureOf(new BodyReader($clock, 30.0, $clock), $reply, []);

        self::assertStringContainsString('ended after 5 of 10 bytes', $failure->getMessage());
    }

    public function testTheCallsBoundEndsTheRead(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $reply = new Reply(200, [], new ScriptedBody(['x']));

        $failure = $this->failureOf(new BodyReader($clock, 30.0, $clock), $reply, [new Deadline($clock, 0.0)]);

        self::assertTrue($failure->timedOut);
    }

    public function testTheAttemptDeadlineEndsTheRead(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $reply = new Reply(200, [], new ScriptedBody(['x']));

        $failure = $this->failureOf(
            new BodyReader($clock, 30.0, $clock),
            $reply,
            [],
            new Deadline($clock, 0.0),
        );

        self::assertTrue($failure->timedOut);
        self::assertStringContainsString('The attempt timed out while reading the body', $failure->getMessage());
    }

    public function testAGenericTransportFailureAfterTheAttemptDeadlineIsATimeout(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $body = new class($clock) implements BodyStream {
            public function __construct(private readonly VirtualClock $clock) {}

            #[\Override]
            public function read(): ?string
            {
                $this->clock->sleep(6);

                throw new BodyFailure('The response body broke: connection reset', false);
            }

            #[\Override]
            public function close(): void {}
        };

        $failure = $this->failureOf(
            new BodyReader($clock, 30.0, $clock),
            new Reply(200, [], $body),
            [],
            new Deadline($clock, 6.0),
        );

        self::assertTrue($failure->timedOut);
        self::assertStringContainsString('The attempt timed out while reading the body', $failure->getPrevious()?->getMessage() ?? '');
    }

    public function testAClosingFailureIsIgnored(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $body = new class implements BodyStream {
            private bool $sent = false;

            #[\Override]
            public function read(): ?string
            {
                if ($this->sent) {
                    return null;
                }
                $this->sent = true;

                return 'ok';
            }

            #[\Override]
            public function close(): void
            {
                throw new BodyFailure('already closed');
            }
        };

        $response = (new BodyReader($clock, 30.0, $clock))->read(new Reply(200, [], $body), CallBounds::of());

        self::assertSame('ok', $response->body);
    }

    public function testARetryAfterDateCountsFromTheLocalClockWhenTheDateHeaderIsMalformed(): void
    {
        $response = new Response(429, [['Retry-After', 'Tue, 01 Dec 2026 12:00:30 GMT'], ['Date', 'yesterday']], '');

        self::assertSame(30.0, $response->retryAfter(1_796_126_400.0));
        self::assertSame(30.0, (new Response(429, [['Retry-After', 'Tue, 01 Dec 2026 12:00:30 GMT'], ['Date', 'Tue, 01 Dec 2026 12:00:00 GMT']], ''))->retryAfter(0.0));
    }

    public function testRetryAfterSecondsUseIntegerParsingAndOverflowIsUnparsable(): void
    {
        $retryAfter = static fn (string $value): ?float => (new Response(429, [['Retry-After', $value]], ''))->retryAfter(0.0);

        self::assertSame(30.0, $retryAfter('00030'));
        self::assertSame(31_536_000.0, $retryAfter((string) PHP_INT_MAX));
        self::assertSame(31_536_000.0, $retryAfter('31536001'));
        self::assertNull($retryAfter((string) PHP_INT_MAX.'0'));
        self::assertNull($retryAfter('1e3'));
        self::assertNull($retryAfter('-1'));
    }

    public function testABodyStillCarryingAContentEncodingDoesNotSetTheUnsupportedEncodingOnAnEmptyBody(): void
    {
        $clock = new VirtualClock(1_796_126_400.0);
        $reply = new Reply(200, [['x-encoded-content-encoding', 'gzip']], new ScriptedBody(['{"id":"a"']));

        $response = (new BodyReader($clock, 30.0, $clock))->read($reply, CallBounds::of());
        self::assertSame('{"id":"a"', $response->body);
        self::assertNull($response->unsupportedEncoding);
    }

    /**
     * @param list<Deadline> $bounds
     */
    private function failureOf(BodyReader $reader, Reply $reply, array $bounds, ?Deadline $attempt = null): BodyReadFailure
    {
        try {
            $reader->read($reply, CallBounds::of(...$bounds), $attempt);
        } catch (BodyReadFailure $failure) {
            return $failure;
        }

        self::fail('The body read should have failed');
    }
}
