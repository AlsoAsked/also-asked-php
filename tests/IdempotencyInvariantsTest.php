<?php

declare(strict_types=1);

namespace AlsoAsked\Api\Tests;

use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Exception\UnexpectedResponseException;
use AlsoAsked\Api\Internal\ClientFactory;
use AlsoAsked\Api\Internal\Config;
use AlsoAsked\Api\Internal\Seams;
use AlsoAsked\Api\Internal\Tuning;
use AlsoAsked\Api\SearchOptions;
use AlsoAsked\Api\Tests\Conformance\OutcomeScriptTransport;
use AlsoAsked\Api\Tests\Conformance\Support;
use AlsoAsked\Api\Tests\Conformance\VirtualClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Random POST /search scripts over a fake transport: whatever the responses, a search is never sent under two keys,
 * a resend after an unknown outcome is asynchronous, and an exception without a proof of no search carries the key.
 *
 * @internal
 */
#[CoversNothing]
final class IdempotencyInvariantsTest extends TestCase
{
    /** The POST outcomes after which a search may exist. */
    private const AMBIGUOUS = ['reset', 'timeout', '500', '502', '503-invalid-body', '409', 'cut'];

    /** The typed errors that prove no search exists under the key. */
    private const PROOFS = ['400', '402-credits', '422'];

    private const ACTIONS = [
        'reset', 'timeout', '500', '500-internal', '502', '503-invalid-body', '525', '429', '409', '400', '402-credits',
        '402-plan', '422', '401', '403-edge', '302', 'cut', 'garbage', 'ok',
    ];

    public function testRandomResponseScriptsNeverBreakTheIdempotencyInvariants(): void
    {
        $search = Support::present() ? \file_get_contents(__DIR__.'/../conformance/scenarios/bodies/search.json') : false;
        if ($search === false) {
            if (Support::inCi()) {
                self::fail('The conformance submodule is empty; run git submodule update --init');
            }
            self::markTestSkipped('Run git submodule update --init for the conformance suite.');
        }
        $random = new Randomizer(new Mt19937(20_261_209));
        $problems = [];
        for ($run = 0; $run < 3000; ++$run) {
            \array_push($problems, ...$this->problemsOfOneRun($run, $search, $random));
        }

        self::assertSame([], \array_slice($problems, 0, 10));
    }

    /**
     * @return list<string>
     */
    private function problemsOfOneRun(int $run, string $search, Randomizer $random): array
    {
        $script = [];
        for ($i = $random->getInt(1, 5); $i > 0; --$i) {
            $script[] = self::ACTIONS[$random->getInt(0, \count(self::ACTIONS) - 1)];
        }
        $clock = new VirtualClock(1_796_126_400.0);
        $transport = new OutcomeScriptTransport($script, $clock, $search);
        $config = new Config('aa-sandbox-SECRETabcdefghijklmnopqrstuvwxyz0123', null, 'https://api.example.test/v1.1', new Tuning(null, $random->getInt(0, 3), 60, null));
        $client = ClientFactory::create($config, $transport, new Seams($clock, static fn (): float => 0.5));
        $ownKey = $random->getInt(0, 3) === 0 ? "caller-key-{$run}" : null;
        $deadline = $random->getInt(0, 3) === 0 ? 2.5 : null;
        $perform = $random->getInt(0, 1) === 1;
        $error = null;

        try {
            $options = new SearchOptions(idempotencyKey: $ownKey);
            $perform
                ? $client->performSearch(['When to plant out broad beans?'], $options, deadline: $deadline)
                : $client->startSearch(['When to plant out broad beans?'], $options, deadline: $deadline);
        } catch (AlsoAskedException $caught) {
            $error = $caught;
        }
        $posts = $transport->posts;
        $label = "run {$run} ".\implode(',', \array_column($posts, 'action')).' -> '.($error === null ? 'returned' : $error::class);

        return [
            ...$this->keyProblems($label, $posts, $ownKey),
            ...$this->bodyProblems($label, $posts),
            ...$this->errorProblems($label, \array_column($posts, 'action'), $error, $deadline),
        ];
    }

    /**
     * @param list<array{action: string, key: null|string, body: array<array-key, mixed>}> $posts
     *
     * @return list<string>
     */
    private function keyProblems(string $label, array $posts, ?string $ownKey): array
    {
        $keys = \array_values(\array_unique(\array_column($posts, 'key')));
        $problems = [];
        if (\count($keys) > 1) {
            $problems[] = "{$label}: several keys";
        }
        if ($ownKey !== null && $keys !== [] && $keys[0] !== $ownKey) {
            $problems[] = "{$label}: caller key not used";
        }

        return $problems;
    }

    /**
     * @param list<array{action: string, key: null|string, body: array<array-key, mixed>}> $posts
     *
     * @return list<string>
     */
    private function bodyProblems(string $label, array $posts): array
    {
        $problems = [];
        $first = null;
        $seenAmbiguous = false;
        foreach ($posts as $index => $post) {
            $body = $post['body'];
            if ($seenAmbiguous && ($body['async'] ?? null) !== true) {
                $problems[] = "{$label}: attempt ".($index + 1).' after an ambiguous one was not async';
            }
            unset($body['async']);
            $first ??= $body;
            if ($body !== $first) {
                $problems[] = "{$label}: body changed on attempt ".($index + 1);
            }
            $seenAmbiguous = $seenAmbiguous || \in_array($post['action'], self::AMBIGUOUS, true);
        }

        return $problems;
    }

    /**
     * @param list<string> $actions
     *
     * @return list<string>
     */
    private function errorProblems(string $label, array $actions, ?AlsoAskedException $error, ?float $deadline): array
    {
        $last = $actions === [] ? null : $actions[\count($actions) - 1];
        $ambiguous = \array_intersect($actions, self::AMBIGUOUS) !== [];
        $problems = [];
        $isUnknown = $error instanceof SearchOutcomeUnknownException;
        if ($error === null && $last !== null && !\in_array($last, ['ok', 'garbage'], true)) {
            $problems[] = "{$label}: the call returned normally after {$last}";
        }
        if ($error !== null && $last === 'ok') {
            $problems[] = "{$label}: a complete 2xx was reported as an error";
        }
        if ($error !== null && !\in_array($last, ['ok', 'garbage'], true) && $ambiguous) {
            $proved = \in_array($last, self::PROOFS, true);
            if (!$proved && !$isUnknown) {
                $problems[] = "{$label}: an ambiguous POST ended without a key to resend";
            }
            if ($proved && $isUnknown) {
                $problems[] = "{$label}: a proof of no search was reported as outcome unknown";
            }
        }
        if ($isUnknown && !$ambiguous && $deadline === null) {
            $problems[] = "{$label}: outcome unknown with no ambiguous attempt";
        }
        if ($last === 'garbage') {
            if (!$error instanceof UnexpectedResponseException) {
                $problems[] = "{$label}: an undecodable 2xx did not raise UnexpectedResponseException";
            } elseif ($ambiguous && $error->idempotencyKey === null) {
                $problems[] = "{$label}: an undecodable 2xx after ambiguity carries no key";
            }
        }

        return $problems;
    }
}
