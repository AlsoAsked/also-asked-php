<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start verify_webhook helper.verifyWebhook
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\WebhookMalformedBodyException;
use AlsoAsked\Api\Exception\WebhookVerificationException;
use AlsoAsked\Api\Testing\WebhookSigner;
use AlsoAsked\Api\Webhooks;

/**
 * Answer a delivery from its raw body and headers; no framework is needed.
 *
 * @param array<null|list<null|string>|string> $headers
 *
 * @return int the HTTP status to answer with
 *
 * @throws ConfigurationException
 */
function handle(string $rawBody, array $headers, string $signingKey, Environment $appEnvironment): int
{
    try {
        $event = Webhooks::verify($rawBody, $headers, $signingKey);
    } catch (WebhookVerificationException $e) {
        echo "Rejected: {$e->reason->value}\n";

        return 401;
    } catch (WebhookMalformedBodyException) {
        echo "Malformed body; log it and answer 2xx so it isn't redelivered\n";

        return 200;
    }
    if ($event->environment?->is($appEnvironment) !== true) {
        echo "Ignored an event from {$event->environment?->value}\n";

        return 200;
    }
    echo "Event {$event->eventId} for search {$event->search->id}\n";

    return 200;
}

$signingKey = getenv('ALSOASKED_WEBHOOK_SIGNING_KEY');
if ($signingKey === false || $signingKey === '') {
    throw new RuntimeException('ALSOASKED_WEBHOOK_SIGNING_KEY is not set');
}

$body = WebhookSigner::sampleBody();
$signed = WebhookSigner::sign($body, $signingKey);

// A delivery without the signature headers is rejected.
handle($body, ['Content-Type' => 'application/json'], $signingKey, Environment::Sandbox);
// A signed delivery from another environment is acknowledged and ignored.
handle($body, $signed, $signingKey, Environment::Sandbox);
// A signed delivery from this app's environment is accepted.
handle($body, $signed, $signingKey, Environment::Live);
// snippet:end
