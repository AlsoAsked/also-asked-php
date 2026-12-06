<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

// snippet:start handle_errors op.performSearch
use AlsoAsked\Api\AlsoAskedClient;
use AlsoAsked\Api\Exception as AlsoAsked;

$report = static function (AlsoAsked\AlsoAskedException $e): void {
    \printf(
        "%s: %s\n  request ID %s, Ray ID %s, retryable %s\n",
        $e::class,
        $e->getMessage(),
        $e->requestId ?? 'none',
        $e->rayId ?? 'none',
        $e->retryable ? 'yes' : 'no',
    );
};

try {
    $client = AlsoAskedClient::fromEnv();
    $search = $client->performSearch(['how to make cold brew']);
    echo "Search {$search->id} is complete\n";
} catch (AlsoAsked\SearchOutcomeUnknownException $e) {
    $report($e);
    echo "Resend the same terms and options with the key {$e->idempotencyKey}, not a new search\n";
} catch (AlsoAsked\SearchWaitTimeoutException $e) {
    $report($e);
    echo "Still running: call waitForSearch() with {$e->searchId}\n";
} catch (AlsoAsked\SearchDeletedException $e) {
    $report($e);
} catch (AlsoAsked\ValidationException $e) {
    $report($e);
    foreach ($e->fieldErrors as $fieldError) {
        echo "  {$fieldError->field}: {$fieldError->message}\n";
    }
} catch (AlsoAsked\IdempotencyKeyMismatchException $e) {
    $report($e);
} catch (AlsoAsked\AuthenticationException $e) {
    $report($e);
} catch (AlsoAsked\InsufficientPlanException $e) {
    $report($e);
} catch (AlsoAsked\InsufficientCreditsException $e) {
    $report($e);
} catch (AlsoAsked\BadRequestException $e) {
    $report($e);
} catch (AlsoAsked\NotFoundException $e) {
    $report($e);
} catch (AlsoAsked\UnknownEndpointException $e) {
    $report($e);
} catch (AlsoAsked\MethodNotAllowedException $e) {
    $report($e);
} catch (AlsoAsked\RateLimitException $e) {
    $report($e);
    echo 'Retry after ', $e->retryAfter ?? 'a few', " seconds\n";
} catch (AlsoAsked\ServerException $e) {
    $report($e);
} catch (AlsoAsked\ApiException $e) {
    $report($e);
    echo "HTTP {$e->statusCode}\n";
} catch (AlsoAsked\UnexpectedResponseException $e) {
    $report($e);
} catch (AlsoAsked\ApiTimeoutException $e) {
    $report($e);
} catch (AlsoAsked\ApiConnectionException $e) {
    $report($e);
} catch (AlsoAsked\ConfigurationException $e) {
    $report($e);
} catch (AlsoAsked\InvalidArgumentException $e) {
    $report($e);
    echo "Check the argument {$e->argument}\n";
} catch (AlsoAsked\AlsoAskedException $e) {
    // A class a newer version of the SDK adds.
    $report($e);
}
// snippet:end
