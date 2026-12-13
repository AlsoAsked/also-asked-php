<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start serverless op.startSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\InvalidArgumentException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\Exception\SearchOutcomeUnknownException;
use AlsoAsked\Api\SearchOptions;

// A 429 that asks for a wait is raised at once, and a deadline bounds each call; the webhook carries the result.
$client = AlsoAskedClient::fromEnv(maxRetryWait: 0);

return static function (array $event) use ($client): array {
    $body = json_decode(is_string($event['body'] ?? null) ? $event['body'] : '{}', true, 512, JSON_THROW_ON_ERROR);
    $terms = is_array($body) && is_array($body['terms'] ?? null)
        ? array_values(array_filter($body['terms'], is_string(...)))
        : ['When to plant out broad beans?'];
    // A caller that sends the request again sends the same key, so a retry can't start a second search.
    $headers = array_change_key_case(is_array($event['headers'] ?? null) ? $event['headers'] : []);
    $callerKey = is_string($headers['idempotency-key'] ?? null) ? $headers['idempotency-key'] : null;

    try {
        $key = $callerKey ?? $client->newIdempotencyKey();
        $search = $client->startSearch($terms, new SearchOptions(notifyWebhooks: true, idempotencyKey: $key), deadline: 10);
    } catch (InvalidArgumentException $e) {
        return ['statusCode' => 400, 'body' => $e->getMessage()];
    } catch (RateLimitException $e) {
        return ['statusCode' => 429, 'body' => (string) $e->retryAfter];
    } catch (SearchOutcomeUnknownException $e) {
        // The search may exist: the caller sends the same request again with this key.
        return ['statusCode' => 503, 'headers' => ['Idempotency-Key' => $e->idempotencyKey], 'body' => 'Send the request again.'];
    } catch (AlsoAskedException $e) {
        return ['statusCode' => 500, 'body' => $e->getMessage()];
    }

    return ['statusCode' => 202, 'headers' => ['Idempotency-Key' => $key], 'body' => $search->id];
};
// snippet:end
