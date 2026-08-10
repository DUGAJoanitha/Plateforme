<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Defense-in-depth for the forced password-change flow: even if a token
 * somehow carried full abilities, an account still flagged
 * must_change_password may not reach anything except /auth/change-password.
 * The login-issued token is already scoped to the `password_change_only`
 * ability (which the `abilities:*` group rejects on its own), so in practice
 * this middleware is what actually renders the account-level flag effective.
 */
class EnsurePasswordIsChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->must_change_password && !$request->routeIs('auth.change-password')) {
            abort(403, 'Vous devez changer votre mot de passe avant d\'accéder à cette ressource.');
        }

        return $next($request);
    }
}
