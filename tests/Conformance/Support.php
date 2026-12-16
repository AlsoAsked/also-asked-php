<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests\Conformance;

use AlsoAsked\Api\Internal\Decode\JsonText;

/**
 * Loads scenarios and vectors from the conformance submodule and fills in what the scenarios leave to the runner.
 */
final class Support
{
    private function __construct() {}

    public static function root(): string
    {
        return \dirname(__DIR__, 2).'/conformance';
    }

    /**
     * The contract tag the submodule is checked out at. A CI checkout can lack the tag, so this asks the remote which
     * tag points at the checked-out commit when `git describe` finds none.
     *
     * @throws \RuntimeException
     */
    public static function contractTag(): string
    {
        $root = \escapeshellarg(self::root());
        $exact = \trim((string) \shell_exec("git -C {$root} describe --tags --exact-match 2>/dev/null"));
        if ($exact !== '') {
            return $exact;
        }
        $head = self::contractCommit();
        foreach (\explode("\n", (string) \shell_exec("git -C {$root} ls-remote --tags origin 2>/dev/null")) as $line) {
            [$sha, $ref] = \array_pad(\explode("\t", $line), 2, '');
            if ($sha === $head && $ref !== '') {
                return \str_replace('^{}', '', \preg_replace('~^refs/tags/~', '', $ref) ?? $ref);
            }
        }

        throw new \RuntimeException("No contract tag points at {$head}");
    }

    public static function contractCommit(): string
    {
        return \trim((string) \shell_exec('git -C '.\escapeshellarg(self::root()).' rev-parse HEAD 2>/dev/null'));
    }

    /**
     * Whether the conformance submodule is checked out.
     */
    public static function present(): bool
    {
        return \is_file(self::root().'/scenarios/manifest.json');
    }

    /**
     * Whether a CI service runs the tests, which turns a missing corpus from a skip into a failure.
     */
    public static function inCi(): bool
    {
        $value = \getenv('CI');

        return \is_string($value) && $value !== '' && $value !== 'false';
    }

    /**
     * @return array<string, mixed>
     */
    public static function json(string $path): array
    {
        $text = \file_get_contents($path);
        if ($text === false) {
            throw new \RuntimeException("Can't read {$path}; run git submodule update --init");
        }
        $numbers = [];
        $encoded = self::encodeNumbers($text, $numbers);
        $data = self::convert(\json_decode($encoded, false, 512, JSON_THROW_ON_ERROR), false);
        $data = self::restoreNumbers($data, $numbers);
        \assert(\is_array($data));

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function manifest(): array
    {
        static $manifest = null;

        return $manifest ??= self::json(self::root().'/scenarios/manifest.json');
    }

    /**
     * The id and file of every scenario the manifest lists, and the count it states.
     *
     * @return array{count: int, scenarios: list<array{id: string, file: string}>}
     */
    public static function listing(): array
    {
        $manifest = self::manifest();
        $scenarios = [];
        foreach ($manifest['scenarios'] as $entry) {
            $scenarios[] = ['id' => (string) $entry['id'], 'file' => (string) $entry['file']];
        }

        return ['count' => (int) $manifest['count'], 'scenarios' => $scenarios];
    }

    /**
     * Every scenario and case that applies to PHP.
     *
     * @return list<array{id: string, case: null|string, entry: array<string, mixed>}>
     */
    public static function phpScenarios(): array
    {
        $out = [];
        foreach (self::manifest()['scenarios'] as $entry) {
            if (!\in_array('php', $entry['onlyFor'] ?? ['php'], true)) {
                continue;
            }
            $cases = $entry['cases'] === [] ? [null] : $entry['cases'];
            foreach ($cases as $case) {
                if ($case !== null && !\in_array('php', $case['onlyFor'] ?? ['php'], true)) {
                    continue;
                }
                $out[] = ['id' => $entry['id'], 'case' => $case['name'] ?? null, 'entry' => $entry + ['caseEntry' => $case]];
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public static function scenario(string $id, ?string $case): array
    {
        foreach (self::manifest()['scenarios'] as $entry) {
            if ($entry['id'] === $id) {
                $scenario = self::json(self::root().'/'.$entry['file']);
                if ($case !== null) {
                    $scenario = self::mergeCase($scenario, $scenario['cases'][$case]);
                }

                return $scenario;
            }
        }

        throw new \RuntimeException("No scenario {$id}");
    }

    /**
     * The runtime conditions the manifest carries for a scenario and, when given, its case.
     *
     * @return list<string>
     */
    public static function manifestRequires(string $id, ?string $case): array
    {
        foreach (self::manifest()['scenarios'] as $entry) {
            if ($entry['id'] !== $id) {
                continue;
            }
            $requires = [];
            if (\is_string($entry['requires'] ?? null)) {
                $requires[] = $entry['requires'];
            }
            if ($case !== null) {
                foreach ($entry['cases'] ?? [] as $caseEntry) {
                    if (($caseEntry['name'] ?? null) !== $case) {
                        continue;
                    }
                    if (\is_string($caseEntry['requires'] ?? null)) {
                        $requires[] = $caseEntry['requires'];
                    }

                    break;
                }
            }

            return $requires;
        }

        return [];
    }

    /**
     * A case's own runtime condition, which applies with its scenario's, not in its place.
     */
    public static function caseRequires(string $id, ?string $case): ?string
    {
        if ($case === null) {
            return null;
        }
        foreach (self::manifest()['scenarios'] as $entry) {
            if ($entry['id'] === $id) {
                $requires = self::json(self::root().'/'.$entry['file'])['cases'][$case]['requires'] ?? null;

                return \is_string($requires) ? $requires : null;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $scenario
     * @param array<string, mixed> $case
     *
     * @return array<string, mixed>
     */
    public static function mergeCase(array $scenario, array $case): array
    {
        unset($scenario['cases']);
        if (isset($case['client'])) {
            $scenario['client'] = [...($scenario['client'] ?? []), ...$case['client']];
        }
        foreach (['exchanges', 'expect', 'onlyFor'] as $key) {
            if (\array_key_exists($key, $case)) {
                $scenario[$key] = $case[$key];
            }
        }

        return $scenario;
    }

    /**
     * @param array<string, mixed> $scenario
     */
    public static function apiKey(array $scenario): string
    {
        $client = $scenario['client'] ?? [];
        $value = $client['apiKey'] ?? ($client['env']['ALSOASKED_API_KEY'] ?? '');

        return match ($value) {
            '$sandboxKey' => 'aa-sandbox-conformance0000000000000000000000000000',
            '$liveKey' => 'aa-live-conformance0000000000000000000000000000',
            default => \is_string($value) ? $value : '',
        };
    }

    /**
     * @param array<string, mixed> $reply
     */
    public static function replyBody(array $reply): string
    {
        $body = $reply['body'] ?? null;
        if ($body === null) {
            return '';
        }
        if (\array_key_exists('json', $body)) {
            return self::encodeJson($body['json']);
        }
        if (isset($body['text'])) {
            return (string) $body['text'];
        }
        if (isset($body['file'])) {
            $data = \file_get_contents(self::root().'/scenarios/'.$body['file']);
            if ($data === false) {
                throw new \RuntimeException("Can't read {$body['file']}");
            }

            return \str_ends_with($body['file'], '.b64') ? (string) \base64_decode((string) \preg_replace('/\s+/', '', $data), true) : $data;
        }
        $generated = $body['generated'];
        if ($generated['kind'] === 'search') {
            return self::generatedSearch((int) ($generated['terms'] ?? 1), (int) ($generated['depth'] ?? 2));
        }
        $size = (int) $generated['bytes'];
        if ($generated['kind'] === 'filler-html') {
            return \substr('<html><body>'.\str_repeat('<p>Bad gateway.</p>', \intdiv($size, 19) + 1), 0, $size);
        }

        return \str_repeat('x', $size);
    }

    public static function generatedSearch(int $terms, int $depth): string
    {
        $result = static function (array $position, int $level) use (&$result, $depth): array {
            $children = [];
            if ($level < $depth) {
                for ($index = 1; $index <= 3; ++$index) {
                    $children[] = $result([...$position, $index], $level + 1);
                }
            }

            return [
                'question' => 'Generated question at '.\implode('.', $position).'?',
                'position' => $position,
                'answer_excerpt' => \str_repeat('x', 100),
                'answer_href' => 'https://example.com/'.\implode('/', $position),
                'answer_page_title' => 'Example',
                'ai_overview' => false,
                'ai_overview_hrefs' => [],
                'ai_overview_page_titles' => [],
                'results' => $children,
            ];
        };
        $queries = [];
        for ($index = 0; $index < $terms; ++$index) {
            $queries[] = [
                'term' => "generated term {$index}",
                'status' => 'success',
                'language_fallback' => false,
                'region_fallback' => false,
                'results' => [$result([1], 1)],
            ];
        }

        return \json_encode([
            'id' => '9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba',
            'language' => 'en',
            'region' => 'gb',
            'latitude' => 51.5072,
            'longitude' => -0.1276,
            'status' => 'success',
            'deleted' => false,
            'depth' => $depth,
            'cached' => false,
            'created_at' => '2023-01-01T00:00:00+00:00',
            'updated_at' => '2023-01-01T00:00:00+00:00',
            'cached_at' => null,
            'queries' => $queries,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function parseTime(string $value): float
    {
        return (float) (new \DateTimeImmutable($value))->getTimestamp();
    }

    public static function syntheticKey(int $n): string
    {
        return \hash('sha384', "also-asked-sdk-conformance synthetic webhook signing key {$n}");
    }

    /**
     * The webhook vectors PHP owes (the manifest's `vectors`, narrowed by each one's `onlyFor`), whether or not a
     * scenario runs them.
     *
     * @return list<string>
     */
    public static function vectorNames(): array
    {
        $names = [];
        foreach (self::manifest()['vectors'] as $entry) {
            if (\in_array('php', $entry['onlyFor'] ?? ['php'], true)) {
                $names[] = $entry['name'];
            }
        }
        \sort($names);

        return $names;
    }

    /**
     * @return array<string, mixed>
     */
    public static function vector(string $name): array
    {
        return self::json(self::root()."/webhooks/vectors/{$name}.json");
    }

    /**
     * Fill a message placeholder with PHP's own names.
     *
     * @param array<string, mixed> $scenario
     */
    public static function fill(string $text, array $scenario): string
    {
        $key = '00000000-0000-4000-8000-000000000001';
        foreach ($scenario['exchanges'] ?? [] as $exchange) {
            $candidate = $exchange['request']['headers']['required']['Idempotency-Key'] ?? null;
            if (\is_string($candidate) && \preg_match('/^[0-9a-f-]{36}$/', $candidate) === 1) {
                $key = $candidate;

                break;
            }
        }
        foreach ($scenario['steps'] ?? [] as $step) {
            $candidate = $step['args']['idempotencyKey'] ?? null;
            if (\is_string($candidate)) {
                $key = $candidate;

                break;
            }
        }
        $values = [
            'arg.searchId' => 'searchId',
            'input.coordinates' => 'coordinates',
            'op.performSearch' => 'performSearch',
            'helper.waitForSearch' => 'waitForSearch',
            'input.terms' => 'terms',
            'input.idempotencyKey' => 'idempotencyKey',
            'call.waitForSearch' => 'waitForSearch("9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba")',
            'call.performSearchWithKey' => 'performSearch($terms, new SearchOptions(idempotencyKey: "'.$key.'"))',
        ];

        return (string) \preg_replace_callback(
            '/\{([A-Za-z]+(?:\.[A-Za-z0-9_]+)*)\}/',
            static fn (array $match): string => $values[$match[1]] ?? $match[0],
            $text,
        );
    }

    /**
     * @param list<string> $failures
     *
     * @return array{status: string, pass: list<string>, reason?: string}
     */
    public static function result(array $failures, string $pass): array
    {
        if ($failures !== []) {
            return ['status' => 'failed', 'reason' => \implode('; ', \array_slice($failures, 0, 8)), 'pass' => [$pass]];
        }

        return ['status' => 'passed', 'pass' => [$pass]];
    }

    /**
     * Objects become arrays; an empty object inside a reply's `body.json` stays an object, so it encodes as `{}`.
     */
    private static function convert(mixed $value, bool $keepEmpty): mixed
    {
        if ($value instanceof \stdClass) {
            $vars = \get_object_vars($value);
            if ($vars === [] && $keepEmpty) {
                return new \stdClass();
            }
            $out = [];
            foreach ($vars as $key => $item) {
                $out[$key] = self::convert($item, $keepEmpty || $key === 'json' || $key === 'expect');
            }

            return $out;
        }
        if (\is_array($value)) {
            return \array_map(static fn (mixed $item): mixed => self::convert($item, $keepEmpty), $value);
        }

        return $value;
    }

    /**
     * Replace precision-losing number tokens with placeholder strings before decoding.
     *
     * @param array<string, string> $numbers
     */
    private static function encodeNumbers(string $text, array &$numbers): string
    {
        $prefix = "\x00".\bin2hex(\random_bytes(8)).':';

        return JsonText::rewrite($text, static function (string $token) use (&$numbers, $prefix): string {
            if (!self::preserveNumber($token)) {
                return $token;
            }
            $placeholder = $prefix.\count($numbers);
            $numbers[$placeholder] = $token;

            return \json_encode($placeholder, JSON_THROW_ON_ERROR);
        });
    }

    /**
     * Whether a number token would lose precision when decoded to a PHP int or float.
     */
    private static function preserveNumber(string $token): bool
    {
        if (!\str_contains($token, '.') && !\str_contains($token, 'e') && !\str_contains($token, 'E')) {
            $negative = $token[0] === '-';
            $digits = $negative ? \substr($token, 1) : $token;
            $max = $negative ? '9223372036854775808' : '9223372036854775807';

            return \strlen($digits) > 19
                || (\strlen($digits) === 19 && \strcmp($digits, $max) > 0);
        }
        $number = (float) $token;
        if (!\is_finite($number)) {
            return true;
        }
        $mantissa = \explode('e', \strtolower($token))[0];
        $digits = \str_replace('.', '', \ltrim($mantissa, '-'));
        $digits = \rtrim(\ltrim($digits, '0'), '0');

        return \strlen($digits) > 15;
    }

    /**
     * Put BigNumber markers back where the decoded placeholder strings are.
     *
     * @param array<string, string> $numbers
     */
    private static function restoreNumbers(mixed $value, array $numbers): mixed
    {
        if (\is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = self::restoreNumbers($item, $numbers);
            }

            return $out;
        }
        if (\is_string($value) && \array_key_exists($value, $numbers)) {
            return new BigNumber($numbers[$value]);
        }

        return $value;
    }

    /**
     * Encode a reply body's JSON, writing a BigNumber as its exact source token.
     */
    private static function encodeJson(mixed $value): string
    {
        $tokens = [];
        $prepared = self::replaceBigNumbers($value, $tokens);
        $json = \json_encode($prepared, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        foreach ($tokens as $placeholder => $text) {
            $json = \str_replace(\json_encode($placeholder, JSON_THROW_ON_ERROR), $text, $json);
        }

        return $json;
    }

    /**
     * Replace BigNumber markers with unique placeholders and record the source token each stands for.
     *
     * @param array<string, string> $tokens
     */
    private static function replaceBigNumbers(mixed $value, array &$tokens): mixed
    {
        if ($value instanceof BigNumber) {
            $placeholder = '__ALSOASKED_BIGINT_'.\count($tokens).'__';
            $tokens[$placeholder] = $value->text;

            return $placeholder;
        }
        if (\is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = self::replaceBigNumbers($item, $tokens);
            }

            return $out;
        }

        return $value;
    }
}
