<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

use AlsoAsked\Api\Testing\WebhookSigner;
use App\Jobs\ProcessFinishedSearch;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;

// Tests the README route in process with signed bodies. This harness calls the kernel directly and the route sits in
// the `api` group, which has no CSRF middleware, so it can't show a missing CSRF exemption on a route in the `web`
// group; the delivery of the mock server to a running app (run_webhooks.php) tests the route over HTTP.
$signingKey = str_repeat('0', 96);
foreach (['APP_ENV' => 'local', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)), 'CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'null', 'ALSOASKED_WEBHOOK_SIGNING_KEY' => $signingKey] as $name => $value) {
    putenv("{$name}={$value}");
}

/** @var Application $app */
$app = require __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

/**
 * @param array<string, string> $headers
 */
$deliver = static function (string $body, array $headers) use ($kernel): int {
    Bus::fake();
    $request = Request::create('/api/alsoasked/webhook', 'POST', content: $body);
    $request->headers->add($headers);

    return $kernel->handle($request)->getStatusCode();
};
$queued = static fn (): int => Bus::dispatched(ProcessFinishedSearch::class)->count();

$failures = 0;
$check = static function (string $label, bool $ok) use (&$failures): void {
    echo $ok ? 'ok   ' : 'FAIL ', $label, "\n";
    if (!$ok) {
        ++$failures;
    }
};

$body = WebhookSigner::sampleBody();
$signed = WebhookSigner::sign($body, $signingKey);
$status = $deliver($body, $signed);
$check('a valid delivery is queued by search ID', $status === 204 && $queued() === 1);
$status = $deliver($body.' ', $signed);
$check('a tampered body is a 401 and not queued', $status === 401 && $queued() === 0);
$check('a stale delivery is a 401', $deliver($body, WebhookSigner::sign($body, $signingKey, time() - 301)) === 401);
$check('missing headers are a 401', $deliver($body, []) === 401);

$live = str_replace('"environment":"sandbox"', '"environment":"live"', $body);
$status = $deliver($live, WebhookSigner::sign($live, $signingKey));
$check('another environment is acknowledged and not queued', $status === 204 && $queued() === 0);

$malformed = '{"event_id":';
$status = $deliver($malformed, WebhookSigner::sign($malformed, $signingKey));
$check('a malformed authentic body is a 204 and not queued', $status === 204 && $queued() === 0);

exit($failures === 0 ? 0 : 1);
