<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Same pattern as EnsurePasswordIsChanged: the login-issued token is already
 * scoped to `onboarding_only` (rejected by `abilities:*` on its own), but this
 * middleware makes the organisation-level flag the thing that actually gates
 * access, regardless of what abilities a token happens to carry.
 */
class EnsureOnboardingIsComplete
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (
            $user
            && $user->role === 'super_admin'
            && $user->organisation
            && !$user->organisation->onboarding_completed_at
            && !$request->routeIs('onboarding.complete', 'onboarding.status')
        ) {
            abort(403, 'Veuillez terminer la configuration de votre organisation avant de continuer.');
        }

        return $next($request);
    }
}
