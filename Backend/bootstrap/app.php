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
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // This is a pure JSON API — always respond with JSON on /api/*, even if the
        // client didn't send an Accept header (otherwise Laravel falls back to an
        // HTML redirect-with-flashed-errors response for validation failures).
        $exceptions->shouldRenderJsonWhen(function ($request, $e) {
            return $request->is('api/*') || $request->expectsJson();
        });
    })->create();
