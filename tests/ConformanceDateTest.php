<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Internal\Http\Reply;
use AlsoAsked\Api\Internal\Http\Request;
use AlsoAsked\Api\Tests\Conformance\ScriptedTransport;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The in-process transport synthesises Date from the scenario start plus the server offset plus the exchange's window
 * start (or the last earlier window's), and omits it when the reply lists it as omitted.
 *
 * @internal
 */
#[CoversNothing]
final class ConformanceDateTest extends TestCase
{
    private const float START = 1_796_126_400.0;

    public function testDateUsesTheLastEarlierWindowStartAcrossExchanges(): void
    {
        $transport = $this->transport([
            $this->exchange('x1', '/search/one', [5, 10]),
            $this->exchange('x2', '/search/two', null),
        ]);
        $first = $transport->send($this->request('GET', '/search/one'));
        $second = $transport->send($this->request('GET', '/search/two'));

        $expected = \gmdate('D, d M Y H:i:s \G\M\T', (int) (self::START + 30.0 + 5.0));
        self::assertSame($expected, $first->header('Date'));
        self::assertSame($expected, $second->header('Date'));
    }

    public function testDateFallsBackToTheScenarioStartAndOffsetWithoutWindows(): void
    {
        $transport = $this->transport([$this->exchange('x1', '/search/one', null)]);
        $reply = $transport->send($this->request('GET', '/search/one'));

        self::assertSame(
            \gmdate('D, d M Y H:i:s \G\M\T', (int) (self::START + 30.0)),
            $reply->header('Date'),
        );
    }

    public function testDateIsOmittedWhenTheReplyListsItAsOmitted(): void
    {
        $transport = $this->transport([$this->exchange('x1', '/search/one', null, ['omitHeaders' => ['Date']])]);
        $reply = $transport->send($this->request('GET', '/search/one'));

        self::assertSame([], self::dates($reply));
        self::assertNull($reply->header('Date'));
    }

    public function testARepliesOwnDateIsKeptWithoutADuplicate(): void
    {
        $date = 'Tue, 01 Dec 2026 12:00:30 GMT';
        $transport = $this->transport([$this->exchange('x1', '/search/one', null, ['headers' => [['Date', $date]]])]);
        $reply = $transport->send($this->request('GET', '/search/one'));

        self::assertSame([['Date', $date]], self::dates($reply));
        self::assertSame($date, $reply->header('Date'));
    }

    /**
     * @param list<array<string, mixed>> $exchanges
     */
    private function transport(array $exchanges): ScriptedTransport
    {
        return new ScriptedTransport(
            ['exchanges' => $exchanges],
            new VirtualClock(self::START, 30.0, self::START),
            '/v1.1',
        );
    }

    /**
     * @param null|array{0: float, 1: float} $window
     * @param array<string, mixed> $reply
     *
     * @return array<string, mixed>
     */
    private function exchange(string $id, string $path, ?array $window, array $reply = []): array
    {
        return [
            'id' => $id,
            'request' => [
                'method' => 'GET',
                'path' => $path,
                'query' => [],
                'window' => $window,
                'body' => null,
                'headers' => ['required' => [], 'forbidden' => [], 'exactlyOnce' => []],
            ],
            'reply' => ['status' => 200, 'body' => ['json' => []]] + $reply,
        ];
    }

    /**
     * @return list<array{string, string}>
     */
    private static function dates(Reply $reply): array
    {
        return \array_values(\array_filter($reply->headers, static fn (array $header): bool => \strcasecmp($header[0], 'Date') === 0));
    }

    private function request(string $method, string $path): Request
    {
        return new Request($method, 'http://127.0.0.1/v1.1'.$path, [], null, 60.0, 60.0, null);
    }
}
