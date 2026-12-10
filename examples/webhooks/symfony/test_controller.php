<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Testing\WebhookSigner;
use Examples\Webhooks\Symfony\AlsoAskedWebhookController;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;

final class Recorder extends AbstractLogger
{
    /** @var list<string> */
    public array $queued = [];

    /** @var list<string> */
    public array $logs = [];

    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->logs[] = (string) $message;
    }
}

$signingKey = str_repeat('0', 96);
$recorder = new Recorder();
$controller = new AlsoAskedWebhookController(
    $signingKey,
    Environment::Sandbox,
    static function (string $searchId) use ($recorder): void {
        $recorder->queued[] = $searchId;
    },
    static fn (string $searchId): bool => $searchId === 'own-search',
    $recorder,
);

/**
 * @param array<string, string> $headers
 */
$deliver = static function (string $body, array $headers) use ($controller, $recorder): int {
    $recorder->queued = [];
    $request = Request::create('/alsoasked/webhook', 'POST', content: $body);
    $request->headers->add($headers);

    return $controller($request)->getStatusCode();
};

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
$check('a valid delivery is queued by search ID', $status === 204 && $recorder->queued === ['9J1VrsN0ku2E6xW8M5Xh3zylpfZgIcba']);
$status = $deliver($body.' ', $signed);
$check('a tampered body is a 401 and not queued', $status === 401 && $recorder->queued === []);
$check('a stale delivery is a 401', $deliver($body, WebhookSigner::sign($body, $signingKey, time() - 301)) === 401);
$check('missing headers are a 401', $deliver($body, []) === 401);

$live = str_replace('"environment":"sandbox"', '"environment":"live"', $body);
$status = $deliver($live, WebhookSigner::sign($live, $signingKey));
$check('another environment is acknowledged and not queued', $status === 204 && $recorder->queued === []);

$malformed = '{"event_id":';
$status = $deliver($malformed, WebhookSigner::sign($malformed, $signingKey));
$check('a malformed authentic body is a 204 and logged', $status === 204 && $recorder->logs !== []);

exit($failures === 0 ? 0 : 1);
