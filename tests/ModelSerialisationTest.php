<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Enum\PlanTypeValue;
use AlsoAsked\Api\Enum\SearchStatusValue;
use AlsoAsked\Api\Model\Account;
use AlsoAsked\Api\Model\ResponseMeta;
use AlsoAsked\Api\Model\Search;
use AlsoAsked\Api\Model\SearchPage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A model's serialised and JSON forms leave out the metadata of the call that returned it.
 *
 * @internal
 */
#[CoversClass(Account::class)]
#[CoversClass(Search::class)]
#[CoversClass(SearchPage::class)]
final class ModelSerialisationTest extends TestCase
{
    public function testASearchKeepsItsDataAndLeavesOutItsMeta(): void
    {
        $search = $this->search();

        $text = \serialize($search);

        self::assertStringNotContainsString('req_abc123', $text);
        $json = (string) \json_encode($search);
        self::assertStringNotContainsString('req_abc123', $json);
        self::assertStringNotContainsString('queriesPresent', $json);
        self::assertStringContainsString('"id":"s-1"', $json);

        $restored = \unserialize($text);
        self::assertInstanceOf(Search::class, $restored);
        self::assertSame('s-1', $restored->id);
        self::assertSame('success', $restored->status?->value);
        self::assertNull($restored->meta);
        self::assertTrue($restored->isComplete());
    }

    public function testAnAccountAndAPageRestoreWithEmptyMeta(): void
    {
        $account = new Account('a-1', 'Ada', 'ada@example.com', new PlanTypeValue('free'), 3, 2, 1, new \DateTimeImmutable('2026-12-01T00:00:00Z'), new \DateTimeImmutable('2026-01-01T00:00:00Z'), $this->meta());
        $page = new SearchPage([], 5, 2, $this->meta());

        foreach ([$account, $page] as $model) {
            self::assertStringNotContainsString('req_abc123', \serialize($model));
            self::assertStringNotContainsString('req_abc123', (string) \json_encode($model));
        }
        self::assertStringContainsString('"credits":3', (string) \json_encode($account));

        $restoredAccount = \unserialize(\serialize($account));
        self::assertInstanceOf(Account::class, $restoredAccount);
        self::assertSame(3, $restoredAccount->credits);
        self::assertNull($restoredAccount->meta->requestId);

        $restoredPage = \unserialize(\serialize($page));
        self::assertInstanceOf(SearchPage::class, $restoredPage);
        self::assertSame(5, $restoredPage->total);
        self::assertNull($restoredPage->meta->requestId);
    }

    private function meta(): ResponseMeta
    {
        return new ResponseMeta('req_abc123', null, null, null);
    }

    private function search(): Search
    {
        $time = new \DateTimeImmutable('2026-12-01T00:00:00Z');

        return new Search('s-1', null, null, null, new SearchStatusValue('success'), false, 2, false, $time, $time, null, [], $this->meta());
    }
}
