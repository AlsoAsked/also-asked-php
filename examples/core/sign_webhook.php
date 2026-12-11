<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start sign_webhook helper.signWebhookForTesting helper.sampleWebhookBody helper.verifyWebhook
use AlsoAsked\Api\Testing\WebhookSigner;
use AlsoAsked\Api\Webhooks;

$body = WebhookSigner::sampleBody();
$headers = WebhookSigner::sign($body, 'a-test-signing-key');

$event = Webhooks::verify($body, $headers, 'a-test-signing-key');
echo "Event {$event->eventId} for search {$event->search->id}\n";
// snippet:end
