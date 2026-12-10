<?php

declare(strict_types=1);

use AlsoAsked\Api\Enum\Environment;
use Examples\Webhooks\Symfony\AlsoAskedWebhookController;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;

require __DIR__.'/../../../vendor/autoload.php';

// A front controller for php -S: the controller from this directory, with the key from the environment and every
// other environment's event ignored.
$logger = new class extends AbstractLogger {
    #[Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        error_log((string) $message);
    }
};
$controller = new AlsoAskedWebhookController(
    (string) getenv('ALSOASKED_WEBHOOK_SIGNING_KEY'),
    Environment::Sandbox,
    static function (string $searchId): void {},
    static fn (string $searchId): bool => false,
    $logger,
);
$controller(Request::createFromGlobals())->send();
