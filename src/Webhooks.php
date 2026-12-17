<?php

declare(strict_types=1);

namespace AlsoAsked\Api;

use AlsoAsked\Api\Exception\ConfigurationException;
use AlsoAsked\Api\Exception\WebhookMalformedBodyException;
use AlsoAsked\Api\Exception\WebhookVerificationException;
use AlsoAsked\Api\Internal\Operation\WebhookVerifier;
use AlsoAsked\Api\Internal\Time\SystemClock;
use AlsoAsked\Api\Model\WebhookEvent;

/**
 * Verifies webhook requests from AlsoAsked.
 */
final class Webhooks
{
    private function __construct() {}

    /**
     * Verify a webhook request's headers, timestamp and signature, then parse its body into a WebhookEvent.
     *
     * Pass the raw body exactly as received: in Laravel and Symfony `$request->getContent()` and
     * `$request->headers->all()`, with PSR-7 `(string) $request->getBody()` and `$request->getHeaders()`, and in plain
     * PHP `file_get_contents('php://input')` and `$_SERVER`. Call it
     * inside the request handler, then queue the event or its search ID, never the raw request.
     *
     * ```php
     * use AlsoAsked\Api\Exception\WebhookVerificationException;
     * use AlsoAsked\Api\Webhooks;
     *
     * try {
     *     $event = Webhooks::verify($request->getContent(), $request->headers->all(), $signingKey);
     * } catch (WebhookVerificationException) {
     *     return new Response('', 401);
     * }
     * echo $event->search->id, "\n";
     * ```
     *
     * @param string $rawBody the request body, byte for byte
     * @param array<null|list<null|string>|string> $headers the request headers; names match in any case, and PHP's
     *                                                      `$_SERVER` keys (`HTTP_X_ALSOASKED_SIGNATURE`) work too
     * @param string $signingKey the webhook signing key, for example from `ALSOASKED_WEBHOOK_SIGNING_KEY`
     *
     * @throws WebhookVerificationException when the request fails verification or is too old: answer 401
     * @throws WebhookMalformedBodyException when the body passed verification but is unusable: answer 2xx and log it
     * @throws ConfigurationException when the signing key is empty, or starts or ends with a space, a control character
     *                                or a character that isn't printable ASCII
     */
    public static function verify(
        string $rawBody,
        array $headers,
        #[\SensitiveParameter]
        string $signingKey,
    ): WebhookEvent {
        return WebhookVerifier::verify($rawBody, $headers, $signingKey, (new SystemClock())->now());
    }
}
