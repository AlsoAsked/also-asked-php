<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start serverless op.startSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception\AlsoAskedException;
use AlsoAsked\Api\Exception\RateLimitException;
use AlsoAsked\Api\SearchOptions;

// A 429 that asks for a wait is raised at once, and a deadline bounds each call; the webhook carries the result.
$client = AlsoAskedClient::fromEnv(maxRetryWait: 0);

return static function (array $event) use ($client): array {
    $body = json_decode(is_string($event['body'] ?? null) ? $event['body'] : '{}', true, 512, JSON_THROW_ON_ERROR);
    $terms = is_array($body) && is_array($body['terms'] ?? null)
        ? array_values(array_filter($body['terms'], is_string(...)))
        : ['When to plant out broad beans?'];

    try {
        $search = $client->startSearch($terms, new SearchOptions(notifyWebhooks: true), deadline: 10);
    } catch (RateLimitException $e) {
        return ['statusCode' => 429, 'body' => (string) $e->retryAfter];
    } catch (AlsoAskedException $e) {
        return ['statusCode' => 500, 'body' => $e->getMessage()];
    }

    return ['statusCode' => 202, 'body' => $search->id];
};
// snippet:end
