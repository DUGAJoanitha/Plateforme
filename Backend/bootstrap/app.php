<?php

use App\Http\Middleware\EnsureOnboardingIsComplete;
use App\Http\Middleware\EnsurePasswordIsChanged;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'password.changed' => EnsurePasswordIsChanged::class,
            'onboarding.completed' => EnsureOnboardingIsComplete::class,
        ]);

        // ApplicationBuilder::withMiddleware() always seeds a default
        // redirectGuestsTo(fn () => route('login')) before this callback
        // runs — fine for the web starter kits it's meant for, fatal here:
        // this is a pure JSON API with no 'login' named route at all. Any
        // unauthenticated request that doesn't explicitly send
        // Accept: application/json (e.g. a plain browser hit, or a client
        // like PowerShell's Invoke-RestMethod) hit Authenticate::
        // redirectTo() -> route('login') -> RouteNotFoundException, a 500
        // instead of the intended 401. Returning null here restores the
        // framework's normal unauthenticated-JSON-response behavior.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // This is a pure JSON API — always respond with JSON on /api/*, even if the
        // client didn't send an Accept header (otherwise Laravel falls back to an
        // HTML redirect-with-flashed-errors response for validation failures).
        $exceptions->shouldRenderJsonWhen(function ($request, $e) {
            return $request->is('api/*') || $request->expectsJson();
        });
    })->create();
