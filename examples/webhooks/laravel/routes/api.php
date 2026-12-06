<?php

declare(strict_types=1);

// snippet:start webhook_laravel helper.verifyWebhook
use AlsoAsked\Api\Enum\Environment;
use AlsoAsked\Api\Exception as AlsoAsked;
use AlsoAsked\Api\Webhooks;
use App\Jobs\ProcessFinishedSearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

// routes/api.php has no CSRF check. A body over PHP's post_max_size gets a 413 from Laravel's ValidatePostSize, so
// raise post_max_size (php.ini or the FPM pool) above your largest searches.
Route::post('/alsoasked/webhook', static function (Request $request): Response {
    try {
        $event = Webhooks::verify(
            $request->getContent(),
            $request->headers->all(),
            \config()->string('services.alsoasked.webhook_signing_key'),
        );
    } catch (AlsoAsked\WebhookVerificationException $e) {
        return \response()->noContent(401);
    } catch (AlsoAsked\WebhookMalformedBodyException $e) {
        // Authentic but unusable: a retry would send the same body, so answer 2xx.
        Log::warning('AlsoAsked webhook body could not be read', ['error' => $e->getMessage()]);

        return \response()->noContent();
    }

    // One signing key signs live and sandbox events: ignore the other environment's.
    $expected = \app()->isProduction() ? Environment::Live : Environment::Sandbox;
    if ($event->environment !== null && !$event->environment->is($expected)) {
        return \response()->noContent();
    }
    // A v1 body has no environment: accept it only for a search this app made.
    if ($event->environment === null && !Cache::has("alsoasked:search:{$event->search->id}")) {
        return \response()->noContent();
    }

    // Queue the search ID, never the raw request; the job branches on the search's status.
    ProcessFinishedSearch::dispatch($event->search->id, $event->eventId);

    return \response()->noContent();
});
// snippet:end
