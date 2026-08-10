<?php

namespace App\Http\Controllers\Auth;

use App\Http\Resources\UserResource;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends \App\Http\Controllers\Controller
{
    /**
     * Send a password reset link to the user's email
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => 'required|email']);

        $status = Password::sendResetLink(
            $request->only('email')
        );

        if ($status === Password::RESET_LINK_SENT) {
            return response()->json([
                'message' => 'Password reset link sent to your email',
            ]);
        }

        throw ValidationException::withMessages([
            'email' => [trans($status)],
        ]);
    }

    /**
     * Reset password using the token from email
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            // Laravel's native rule accepts any standard special character
            // rather than a closed hand-picked list — the previous regex
            // (/^...[A-Za-z\d@$!%*?&]+$/) silently rejected perfectly strong
            // passwords using e.g. '#', ';', or '_'.
            'password' => ['required', 'confirmed', PasswordRule::min(8)->mixedCase()->numbers()->symbols()],
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return response()->json([
                'message' => 'Password reset successfully',
            ]);
        }

        throw ValidationException::withMessages([
            'email' => [trans($status)],
        ]);
    }

    /**
     * Change password for the authenticated user. Reachable either with a
     * full access token (voluntary change from settings) or with the
     * narrowly-scoped `password_change_only` token issued at login when the
     * account has must_change_password set (see AuthController::login).
     */
    public function changePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => 'required|string',
            // Laravel's native rule accepts any standard special character
            // rather than a closed hand-picked list — the previous regex
            // (/^...[A-Za-z\d@$!%*?&]+$/) silently rejected perfectly strong
            // passwords using e.g. '#', ';', or '_'.
            'password' => ['required', 'confirmed', PasswordRule::min(8)->mixedCase()->numbers()->symbols()],
        ]);

        $user = $request->user();

        // Verify the (temporary or current) password.
        if (!Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The provided password is incorrect.'],
            ]);
        }

        // The whole point of a forced change is to move off the temporary
        // password — silently accepting the same one would defeat it.
        if (Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'password' => ['The new password must be different from the current password.'],
            ]);
        }

        $wasForcedChange = $user->must_change_password;

        $user->update([
            'password' => $request->password,
            'must_change_password' => false,
        ]);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'password_changed',
            'model_type' => User::class,
            'model_id' => $user->id,
            'changes' => ['forced' => $wasForcedChange],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // The caller may have only held a password_change_only token — revoke
        // it now and issue the full access token the same way a normal login
        // would, so the client can move straight to the dashboard.
        $user->currentAccessToken()?->delete();
        $token = $user->createToken('api-token', ['*'], now()->addHours(24))->plainTextToken;

        return response()->json([
            'message' => 'Mot de passe modifié avec succès.',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'redirect_to' => '/dashboard',
            'user' => new UserResource($user),
        ]);
    }
}
