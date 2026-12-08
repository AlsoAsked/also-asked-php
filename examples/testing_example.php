<?php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

// snippet:start testing helper.verifyWebhook helper.signWebhookForTesting helper.sampleWebhookBody
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\WebhookMalformedBodyException;
use AlsoAsked\Api\Exception\WebhookVerificationException;
use AlsoAsked\Api\Testing\WebhookSigner;
use AlsoAsked\Api\Webhooks;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * Your own code: read the credits left.
 *
 * @throws AlsoAskedException
 */
function creditsLeft(AlsoAskedClient $client): int
{
    return $client->getAccount()->credits;
}

/**
 * Your own code: answer a webhook delivery for a live app.
 *
 * @param array<string, string> $headers
 *
 * @throws ConfigurationException
 */
function answer(string $body, array $headers, string $signingKey): string
{
    try {
        $event = Webhooks::verify($body, $headers, $signingKey);
    } catch (WebhookVerificationException) {
        return 'rejected';
    } catch (WebhookMalformedBodyException) {
        return 'malformed';
    }

    return $event->environment?->is(Environment::Live) === true ? "queued {$event->search->id}" : 'ignored';
}

// A mock PSR-18 client answers the account call without a network.
$account = json_encode([
    'id' => '6G8QgoK9ar0E1pB7Rl0LN5mxljdAvBWb',
    'name' => 'Example',
    'email' => 'example@example.com',
    'plan_type' => 'pro',
    'credits' => 110,
    'web_credits' => 100,
    'api_credits' => 10,
    'credits_reset_at' => '2023-02-01T00:00:00+00:00',
    'registered_at' => '2023-01-01T00:00:00+00:00',
], JSON_THROW_ON_ERROR);
$mock = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], $account)]);
$client = new AlsoAskedClient(
    'aa-sandbox-0000000000000000',
    environment: Environment::Sandbox,
    httpClient: new Client(['handler' => HandlerStack::create($mock)]),
);
echo 'Credits: ', creditsLeft($client), "\n";

// WebhookSigner signs the deliveries your handler receives in tests.
$key = str_repeat('0', 96);
$live = str_replace('"environment":"sandbox"', '"environment":"live"', WebhookSigner::sampleBody());
$other = WebhookSigner::sampleBody();

echo 'valid: ', answer($live, WebhookSigner::sign($live, $key), $key), "\n";
echo 'tampered: ', answer($live.' ', WebhookSigner::sign($live, $key), $key), "\n";
echo 'stale: ', answer($live, WebhookSigner::sign($live, $key, time() - 301), $key), "\n";
echo 'other environment: ', answer($other, WebhookSigner::sign($other, $key), $key), "\n";
// snippet:end
