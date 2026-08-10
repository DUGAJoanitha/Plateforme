<?php

namespace App\Http\Controllers\Auth;

use App\Http\Resources\UserResource;
use App\Services\TrustedDeviceService;
use App\Services\TwoFactorService;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * @group 🔐 Authentification
 *
 * 2FA par code à usage unique envoyé par email (pas de TOTP/application d'authentification).
 */
class TwoFactorController extends \App\Http\Controllers\Controller
{
    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly TrustedDeviceService $trustedDevices,
    ) {
    }

    /**
     * Start enabling 2FA: send a verification code to the user's email.
     */
    public function enableTwoFactor(Request $request): JsonResponse
    {
        $user = $request->user();

        $this->twoFactor->generateAndSend($user);

        return response()->json([
            'message' => 'Un code de vérification a été envoyé à '.$user->email,
        ]);
    }

    /**
     * Confirm 2FA setup with the code that was emailed.
     */
    public function verifyTwoFactorSetup(Request $request): JsonResponse
    {
        $request->validate([
            'code' => 'required|string|size:6',
        ]);

        $user = $request->user();

        if (! $this->twoFactor->verify($user, $request->code)) {
            return response()->json([
                'error' => 'Code invalide ou expiré.',
            ], 422);
        }

        $user->update([
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
        ]);

        return response()->json([
            'message' => 'La 2FA a été activée avec succès.',
            'user' => new UserResource($user),
        ]);
    }

    /**
     * Resend the login-time OTP (e.g. if the user didn't receive the first email).
     * Called with the temp_token issued by AuthController::login().
     */
    public function resendCode(Request $request): JsonResponse
    {
        $this->twoFactor->generateAndSend($request->user());

        return response()->json([
            'message' => 'Un nouveau code a été envoyé.',
        ]);
    }

    /**
     * Verify the login-time OTP and exchange the temp_token for a full access token.
     */
    public function verify2FACode(Request $request): JsonResponse
    {
        $request->validate([
            'code' => 'required|string|size:6',
            'remember_device' => 'boolean',
        ]);

        $user = $request->user();

        if (! $user->two_factor_enabled) {
            return response()->json([
                'error' => "La 2FA n'est pas activée pour ce compte.",
            ], 422);
        }

        if (! $this->twoFactor->verify($user, $request->code)) {
            return response()->json([
                'error' => 'Code invalide ou expiré.',
            ], 422);
        }

        // The temp_token has served its purpose (proving the code reached this user) — replace it.
        $request->user()->currentAccessToken()->delete();
        $token = $user->createToken('api-token', ['*'], now()->addHours(24))->plainTextToken;
        event(new Login('sanctum', $user, false));

        $deviceToken = null;
        if ($request->boolean('remember_device')) {
            $deviceToken = $this->trustedDevices->trust($user, $request);
        }

        return response()->json([
            'message' => 'Authentification réussie',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => new UserResource($user),
            'device_token' => $deviceToken,
        ]);
    }

    /**
     * Disable 2FA. Requires the current password as step-up confirmation
     * (the request is already authenticated with a full access token).
     */
    public function disableTwoFactor(Request $request): JsonResponse
    {
        $request->validate([
            'password' => 'required|string',
        ]);

        $user = $request->user();

        if (! Hash::check($request->password, $user->password)) {
            return response()->json([
                'error' => 'Mot de passe incorrect.',
            ], 422);
        }

        $user->update([
            'two_factor_enabled' => false,
            'two_factor_confirmed_at' => null,
        ]);

        return response()->json([
            'message' => 'La 2FA a été désactivée.',
        ]);
    }

    /**
     * Check 2FA status
     */
    public function check2FAStatus(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'two_factor_enabled' => $user->two_factor_enabled,
            'two_factor_confirmed_at' => $user->two_factor_confirmed_at,
        ]);
    }
}
