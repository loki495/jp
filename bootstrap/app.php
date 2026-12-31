<?php

use App\Http\Middleware\AutoLoginForTrustedRequests;
use App\Http\Middleware\UseStaticAssetsForRemoteHost;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Log;
use Webauthn\Exception\WebauthnException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: array_values(array_filter(array_map('trim', explode(',', (string) Env::get('TRUSTED_PROXIES', '127.0.0.1,172.16.0.0/12'))))));

        $middleware->prependToGroup('web', UseStaticAssetsForRemoteHost::class);

        // Opt-in owner auto-login (all off by default). The router sorts by the priority list, so it has to be
        // placed explicitly: after the session starts, before the 'auth' route middleware.
        $middleware->appendToGroup('web', AutoLoginForTrustedRequests::class);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: AutoLoginForTrustedRequests::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->dontReport(WebauthnException::class);

        $exceptions->render(function (WebauthnException $e, Request $request) {
            if (! $request->routeIs('passkey.*')) {
                return null;
            }

            Log::warning('Passkey ceremony rejected.', ['exception' => $e::class, 'message' => $e->getMessage()]);

            $message = __('Passkey verification failed. Please try again.');

            return $request->expectsJson()
                ? response()->json(['message' => $message, 'errors' => ['credential' => [$message]]], 422)
                : back()->withErrors(['credential' => $message]);
        });
    })->create();
