<?php

declare(strict_types=1);

// Before you deploy:
// 1. Raise post_max_size (php.ini or the FPM pool) above your largest search. Over PHP's 8M default, Laravel's
//    ValidatePostSize answers a delivery with a 413, and this handler never runs. Skip TrimStrings and
//    ConvertEmptyStringsToNull for this route, as bootstrap/app.php does: from Laravel 13 they answer a 413 when the
//    keys of a JSON body add up to more than 20 MiB.
// 2. Keep the route out of CSRF protection. Put it in routes/api.php (run `php artisan install:api` if your app has
//    none), or exempt it with `$middleware->preventRequestForgery(except: ['alsoasked/webhook'])`. In Laravel 13
//    `withoutMiddleware([ValidateCsrfToken::class])` doesn't remove it.
// 3. Record each search you start, so the handler can accept a version 1 body for it, for example
//    `Cache::put("alsoasked:search:{$search->id}", true, now()->addDay())` after startSearch().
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

Route::post('/alsoasked/webhook', static function (Request $request): Response {
    try {
        $event = Webhooks::verify(
            $request->getContent(),
            $request->headers->all(),
            config()->string('services.alsoasked.webhook_signing_key'),
        );
    } catch (AlsoAsked\WebhookVerificationException) {
        // Not from AlsoAsked, or too old.
        return response()->noContent(401);
    } catch (AlsoAsked\WebhookMalformedBodyException $e) {
        // Authentic but unusable: a retry would send the same body, so answer 2xx.
        Log::warning('AlsoAsked webhook body could not be read', ['error' => $e->getMessage()]);

        return response()->noContent();
    }

    // One signing key signs live and sandbox events: ignore the other environment's.
    $expected = app()->isProduction() ? Environment::Live : Environment::Sandbox;
    if ($event->environment !== null && !$event->environment->is($expected)) {
        return response()->noContent();
    }
    // A version 1 body has no environment: accept it only for a search this app recorded when it started it.
    if ($event->environment === null && !Cache::has("alsoasked:search:{$event->search->id}")) {
        return response()->noContent();
    }

    // Queue the search ID, never the raw request; the job branches on the search's status.
    ProcessFinishedSearch::dispatch($event->search->id, $event->eventId);

    return response()->noContent();
});
// snippet:end
