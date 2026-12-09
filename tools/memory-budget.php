<?php

declare(strict_types=1);

/*
 * The memory budget (plan section 2.12): decode a generated search of 1,000 terms at depth 3 and print the peak memory
 * and the time, for the README's `memory_limit` figure. It gates nothing but the decode completing.
 *
 *     php -d memory_limit=-1 tools/memory-budget.php [bytes-per-term]
 */

use AlsoAsked\Api\Internal\Decode\Json;
use AlsoAsked\Api\Internal\Decode\SearchHydrator;
use AlsoAsked\Api\Model\ResponseMeta;

require \dirname(__DIR__).'/vendor/autoload.php';

$perTerm = (int) ($_SERVER['argv'][1] ?? 44_000);
$excerpt = \str_repeat('x', \max(1, \intdiv($perTerm, 13) - 150));

/**
 * @param list<int> $position
 *
 * @return array<string, mixed>
 */
$result = static function (array $position, int $level) use (&$result, $excerpt): array {
    $children = [];
    if ($level < 3) {
        for ($index = 1; $index <= 3; ++$index) {
            $children[] = $result([...$position, $index], $level + 1);
        }
    }

    return [
        'question' => 'Question '.\implode('.', $position).'?',
        'position' => $position,
        'answer_excerpt' => $excerpt,
        'answer_href' => 'https://example.com/'.\implode('/', $position),
        'answer_page_title' => 'Example',
        'ai_overview' => false,
        'ai_overview_hrefs' => [],
        'ai_overview_page_titles' => [],
        'results' => $children,
    ];
};
$queries = [];
for ($term = 0; $term < 1000; ++$term) {
    $queries[] = ['term' => "term {$term}", 'status' => 'success', 'language_fallback' => false, 'region_fallback' => false, 'results' => [$result([1], 1)]];
}
$body = \json_encode([
    'id' => '9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba',
    'language' => 'en',
    'region' => 'gb',
    'status' => 'success',
    'deleted' => false,
    'depth' => 3,
    'cached' => false,
    'created_at' => '2023-01-01T00:00:00+00:00',
    'updated_at' => '2023-01-01T00:00:00+00:00',
    'queries' => $queries,
], JSON_THROW_ON_ERROR);
unset($queries);

\gc_collect_cycles();
$before = \memory_get_peak_usage(true);
$started = \hrtime(true);
$search = SearchHydrator::hydrate(Json::parse($body), new ResponseMeta(null, null, null, null));
$seconds = (\hrtime(true) - $started) / 1e9;
$count = \count($search->queries);

\printf(
    "body %.1f MB, %d queries decoded in %.2f s, peak memory %.0f MB (was %.0f MB before the decode)\n",
    \strlen($body) / 1_000_000,
    $count,
    $seconds,
    \memory_get_peak_usage(true) / 1_000_000,
    $before / 1_000_000,
);

exit($count === 1000 ? 0 : 1);
