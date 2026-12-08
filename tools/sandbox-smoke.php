<?php

declare(strict_types=1);

/*
 * The sandbox smoke test (plan sections 3 and 4.6): a few calls against the real sandbox with the key in
 * ALSOASKED_API_KEY, which skips when the account's credits or rate limit are low. It prints no response bodies, sends
 * nothing to production and refuses a key that isn't a sandbox key.
 *
 *     php tools/sandbox-smoke.php [--release]
 */

use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ServerException;
use AlsoAsked\Api\SearchOptions;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\RequestInterface;

require \dirname(__DIR__).'/vendor/autoload.php';

const MIN_CREDITS = 40;
const MIN_RATE_REMAINING = 40;

$options = \getopt('', ['release']);
$release = \is_array($options) && \array_key_exists('release', $options);
$key = \getenv('ALSOASKED_API_KEY');
if (!\is_string($key) || !\str_starts_with($key, 'aa-sandbox-')) {
    \fwrite(STDERR, "ALSOASKED_API_KEY must hold a sandbox key (aa-sandbox-...)\n");

    exit(2);
}

$counter = new class {
    public int $requests = 0;

    public function total(): int
    {
        return $this->requests;
    }
};
$stack = HandlerStack::create();
$stack->push(static function (callable $handler) use ($counter): callable {
    return static function (RequestInterface $request, array $options) use ($handler, $counter): mixed {
        ++$counter->requests;

        return $handler($request, $options);
    };
});
$counting = new Client(['handler' => $stack]);

/**
 * Fail the run with a message.
 */
function expect(bool $condition, string $message): void
{
    if (!$condition) {
        \fwrite(STDERR, "smoke assertion failed: {$message}\n");

        exit(1);
    }
}

try {
    $client = new AlsoAskedClient($key, Environment::Sandbox, httpClient: $counting);
    $account = $client->getAccount();
    $remaining = $account->meta->rateLimit?->remaining;
    if ($account->credits < MIN_CREDITS || ($remaining !== null && $remaining < MIN_RATE_REMAINING)) {
        $message = "Too few credits ({$account->credits}) or rate-limit requests left; ";
        if ($release) {
            \fwrite(STDERR, $message."failing, because a release needs the smoke test\n");

            exit(1);
        }
        // The annotation is how the release task tells a skipped smoke test from a passed one (plan section 4.3).
        \fwrite(STDOUT, "::warning title=sandbox-smoke-skipped::{$message}skipping\n");

        exit(0);
    }
    \fwrite(STDOUT, "account ok: {$account->credits} credits, request ID ".($account->meta->requestId ?? 'none')."\n");

    $idempotencyKey = $client->newIdempotencyKey();
    $started = $client->startSearch('when to plant broad beans', new SearchOptions(idempotencyKey: $idempotencyKey));
    $search = $client->waitForSearch($started->id, waitTimeout: 120);
    \expect($search->isComplete(), 'the waited search is complete');
    \expect(($started->meta->idempotencyKey ?? null) === $idempotencyKey, 'the key is in the meta');

    $replayed = $client->startSearch('when to plant broad beans', new SearchOptions(idempotencyKey: $idempotencyKey));
    \expect($replayed->id === $started->id, 'the same key returns the same search');
    \expect($replayed->meta?->replayed === true, 'the replay is flagged');
    \fwrite(STDOUT, "replay ok\n");

    $counter->requests = 0;

    try {
        $client->startSearch('[server_error]');
        \expect(false, 'a [server_error] term must raise ServerException');
    } catch (ServerException $error) {
        \expect($error->retryable, 'a server error is retryable');
        \expect($counter->total() === 3, "a [server_error] term takes three requests, took {$counter->total()}");
    }
    \fwrite(STDOUT, "server_error ok\n");
    $client->deleteSearch($started->id);
    \fwrite(STDOUT, "smoke ok\n");
} catch (AlsoAskedException $error) {
    \fwrite(STDERR, $error::class.': '.$error->getMessage()."\n");

    exit(1);
}
