<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

// The smallest Laravel app that serves routes/api.php, so the README handler runs under a real HTTP server in CI.
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__.'/../routes/api.php')
    ->withMiddleware(static function (Middleware $middleware): void {
        // TrimStrings and ConvertEmptyStringsToNull decode a JSON body, and from Laravel 13 answer 413 when its keys
        // add up to more than 20 MiB, which a webhook for a search of a few hundred terms reaches. The handler reads
        // the raw body, so skip both for its route, which Laravel serves under the api/ prefix of routes/api.php.
        $isWebhook = static fn (Request $request): bool => $request->is('api/alsoasked/webhook');
        $middleware->trimStrings(except: [$isWebhook]);
        $middleware->convertEmptyStringsToNull(except: [$isWebhook]);
    })
    ->withExceptions(static function (Exceptions $exceptions): void {})
    ->create()
;
