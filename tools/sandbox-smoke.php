<?php

declare(strict_types=1);

/*
 * The sandbox smoke test: calls against the real sandbox with the key in ALSOASKED_API_KEY,
 * which skips, with a `sandbox-smoke-skipped` annotation, when the account's credits or rate limit are low and fails
 * under --release. It prints no response bodies, sends nothing to production, refuses a key that isn't a sandbox key
 * and deletes the searches it created.
 *
 *     php tools/sandbox-smoke.php [--release]
 */

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\InsufficientCreditsException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\Exception\ServerException;
use AlsoAsked\Api\SearchOptions;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require \dirname(__DIR__).'/vendor/autoload.php';

const MIN_CREDITS = 40;
const MIN_RATE_REMAINING = 40;
const EXPECTED_ATTEMPTS = 3;
const ITERATOR_ITEMS = 5;

/**
 * A failed assertion of the smoke test.
 */
final class SmokeFailure extends RuntimeException {}

/**
 * Counts the requests of the injected client and keeps the idempotency key of each and the HTTP versions seen.
 */
final class Traffic
{
    /** @var list<string> the Idempotency-Key header of each request since the last reset, empty when it had none */
    public array $keys = [];

    /** @var array<string, true> */
    public array $versions = [];

    public function reset(): void
    {
        $this->keys = [];
    }

    public function count(): int
    {
        return \count($this->keys);
    }
}

/**
 * Fail the run with a message.
 *
 * @throws SmokeFailure
 */
function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new SmokeFailure("smoke assertion failed: {$message}");
    }
}

/**
 * A Guzzle client that records its traffic, on curl when it is loaded so that the HTTP version is the negotiated one.
 */
function countingClient(Traffic $traffic): Client
{
    $stack = \extension_loaded('curl') ? HandlerStack::create(new CurlHandler()) : HandlerStack::create();
    $stack->push(static function (callable $handler) use ($traffic): callable {
        return static function (RequestInterface $request, array $options) use ($handler, $traffic): mixed {
            $traffic->keys[] = $request->getHeaderLine('Idempotency-Key');

            return $handler($request, $options)->then(static function (ResponseInterface $response) use ($traffic): ResponseInterface {
                $traffic->versions[$response->getProtocolVersion()] = true;

                return $response;
            });
        };
    });

    return new Client(['handler' => $stack]);
}

/**
 * @throws SmokeFailure
 */
function sameKeys(Traffic $traffic, string $key, string $term): void
{
    \expect($traffic->count() === EXPECTED_ATTEMPTS, "a {$term} term takes three requests, took {$traffic->count()}");
    \expect(\array_unique($traffic->keys) === [$key], "the three {$term} requests carry one key");
}

$options = \getopt('', ['release']);
$release = \is_array($options) && \array_key_exists('release', $options);
$key = \getenv('ALSOASKED_API_KEY');
if (!\is_string($key) || !\str_starts_with($key, 'aa-sandbox-')) {
    \fwrite(STDERR, "ALSOASKED_API_KEY must hold a sandbox key (aa-sandbox-...)\n");

    exit(2);
}

$traffic = new Traffic();
$created = [];
$client = new AlsoAskedClient($key, Environment::Sandbox);
$exit = 0;

try {
    $account = $client->getAccount();
    $remaining = $account->meta->rateLimit?->remaining;
    if ($account->credits < MIN_CREDITS || ($remaining !== null && $remaining < MIN_RATE_REMAINING)) {
        $message = "Too few credits ({$account->credits}) or rate-limit requests left; ";
        if ($release) {
            \fwrite(STDERR, $message."failing, because a release needs the smoke test\n");

            exit(1);
        }
        // The annotation is how the release task tells a skipped smoke test from a passed one.
        \fwrite(STDOUT, "::warning title=sandbox-smoke-skipped::{$message}skipping\n");

        exit(0);
    }
    \fwrite(STDOUT, "account ok: {$account->credits} credits, request ID ".($account->meta->requestId ?? 'none')."\n");

    // [timeout] finishes 120 s after its POST, past the server's 90 s window, so it starts first and is waited for last,
    // and the other checks run inside its 120 s.
    $slow = $client->startSearch('[timeout]');
    $created[] = $slow->id;

    // The SDK-built client, start to finish: a keyed start, the wait, and the replays of the same key.
    $idempotencyKey = $client->newIdempotencyKey();
    $terms = 'when to plant broad beans';
    $started = $client->startSearch($terms, new SearchOptions(idempotencyKey: $idempotencyKey));
    $created[] = $started->id;
    $search = $client->waitForSearch($started->id, waitTimeout: 120);
    \expect($search->isComplete(), 'the waited search is complete');
    \expect(($started->meta->idempotencyKey ?? null) === $idempotencyKey, 'the key is in the meta');
    foreach (['startSearch' => $client->startSearch(...), 'performSearch' => $client->performSearch(...)] as $name => $replay) {
        $replayed = $replay($terms, new SearchOptions(idempotencyKey: $idempotencyKey));
        \expect($replayed->id === $started->id, "{$name} with the same key returns the same search");
        \expect($replayed->meta?->replayed === true, "the {$name} replay is flagged");
    }
    \fwrite(STDOUT, "replay ok\n");

    // The error terms and the free 402, counted through an injected client.
    $counting = new AlsoAskedClient($key, Environment::Sandbox, httpClient: \countingClient($traffic));

    $traffic->reset();
    $errorKey = $counting->newIdempotencyKey();

    try {
        $counting->startSearch('[server_error]', new SearchOptions(idempotencyKey: $errorKey));
        \expect(false, 'a [server_error] term must raise ServerException');
    } catch (ServerException $error) {
        \expect($error->retryable, 'a server error is retryable');
        \sameKeys($traffic, $errorKey, '[server_error]');
    }
    \fwrite(STDOUT, "server_error ok\n");

    $traffic->reset();
    $unknownKey = $counting->newIdempotencyKey();

    try {
        $counting->startSearch('[unexpected_error]', new SearchOptions(idempotencyKey: $unknownKey));
        \expect(false, 'an [unexpected_error] term must raise SearchOutcomeUnknownException');
    } catch (SearchOutcomeUnknownException $error) {
        \expect($error->idempotencyKey === $unknownKey, 'the outcome-unknown error carries the key');
        \sameKeys($traffic, $unknownKey, '[unexpected_error]');
    }
    \fwrite(STDOUT, "unexpected_error ok\n");

    $traffic->reset();

    try {
        $counting->startSearch('[rate_limit]');
        \expect(false, 'a [rate_limit] term must raise RateLimitException');
    } catch (RateLimitException) {
        \expect($traffic->count() === EXPECTED_ATTEMPTS, "a [rate_limit] term takes three requests, took {$traffic->count()}");
    }
    foreach (['maxRetries' => [0, 60], 'maxRetryWait' => [2, 0]] as $name => [$maxRetries, $maxRetryWait]) {
        $traffic->reset();
        $once = new AlsoAskedClient($key, Environment::Sandbox, null, null, $maxRetries, $maxRetryWait, \countingClient($traffic));

        try {
            $once->startSearch('[rate_limit]');
            \expect(false, 'a [rate_limit] term must raise RateLimitException');
        } catch (RateLimitException) {
            \expect($traffic->count() === 1, "a [rate_limit] term with {$name} 0 takes one request, took {$traffic->count()}");
        }
    }
    \fwrite(STDOUT, "rate_limit ok\n");

    $traffic->reset();

    try {
        $counting->startSearch(\array_map(static fn (int $index): string => "smoke term {$index}", \range(1, 251)), new SearchOptions(depth: 3));
        \expect(false, 'a 251-term search at depth 3 must raise InsufficientCreditsException');
    } catch (InsufficientCreditsException) {
        \expect($traffic->count() === 1, "the free 402 takes one request, took {$traffic->count()}");
    }
    \fwrite(STDOUT, "402 ok\n");

    // The other sandbox terms.
    foreach (['[error]', '[no_results]', '[delay 1]'] as $term) {
        $created[] = $client->startSearch($term)->id;
    }
    \fwrite(STDOUT, "terms ok\n");

    // The iterator stops after a few items, so a long history costs a page or two.
    $seen = 0;
    foreach ($client->iterateSearches(count: 100) as $summary) {
        if (++$seen >= ITERATOR_ITEMS) {
            break;
        }
    }
    \fwrite(STDOUT, "iterate ok\n");

    \expect($client->waitForSearch($slow->id, waitTimeout: 150)->isComplete(), 'a [timeout] search completes through the wait helper');
    \fwrite(STDOUT, "timeout ok\n");
    \fwrite(STDOUT, 'http version: '.\implode(', ', \array_keys($traffic->versions))."\n");
    \fwrite(STDOUT, "smoke ok\n");
} catch (AlsoAskedException|SmokeFailure $error) {
    \fwrite(STDERR, $error::class.': '.$error->getMessage()."\n");
    $exit = 1;
} finally {
    foreach ($created as $searchId) {
        try {
            $client->deleteSearch($searchId);
        } catch (AlsoAskedException) {
            // Cleanup only: the first failure is the one to report.
        }
    }
}

exit($exit);
