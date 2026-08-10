<?php

namespace App\Http\Controllers\Auth;

use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\Organisation;
use App\Models\User;
use App\Services\TrustedDeviceService;
use App\Services\TwoFactorService;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * @group 🔐 Authentification
 *
 * Gestion des tokens d'accès via Laravel Sanctum.
 */
class AuthController extends \App\Http\Controllers\Controller
{
    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly TrustedDeviceService $trustedDevices,
    ) {
    }

    /**
     * Register a new user
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();

        // Single-tenant in practice — a self-registering user has no way to
        // know or pick an organisation id, so default to the deployment's
        // one organisation (see Organisation::create() in DatabaseSeeder,
        // and OnboardingController for how it's set up). An explicit
        // org_id is still accepted for a future multi-tenant signup flow.
        $org = isset($validated['org_id'])
            ? Organisation::findOrFail($validated['org_id'])
            : Organisation::firstOrFail();

        // Create user — self-registered, so (unlike an admin-created account
        // via UserController::store) the user already chose their own real
        // password and shouldn't be forced to change it again.
        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'org_id' => $org->id,
            'role' => $validated['role'] ?? 'field_agent',
            'must_change_password' => false,
        ]);

        $token = $user->createToken('api-token', ['*'], now()->addHours(24))->plainTextToken;

        return response()->json([
            'message' => 'User registered successfully',
            'user' => new UserResource($user),
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => 86400,
        ], 201);
    }

    /**
     * Login - Step 1: Verify email and password
     * Returns temp_token if 2FA is enabled, or access_token if 2FA is disabled
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = User::where('email', $validated['email'])
            ->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            event(new Failed('sanctum', $user, $validated));

            return response()->json([
                'message' => 'The provided credentials are incorrect.',
                'errors' => [
                    'email' => ['The provided credentials are incorrect.']
                ]
            ], 401);
        }

        if (!$user->is_active) {
            throw ValidationException::withMessages([
                'email' => ['This account is inactive.'],
            ]);
        }

        // Log the login attempt
        $user->update(['last_login_at' => now()]);

        // A forced password change takes priority over everything else: the
        // account was just created (or reset) by an administrator and the
        // user is still on a temporary password, so gate everything except
        // /change-password behind a narrowly-scoped token until it's set.
        if ($user->must_change_password) {
            $scopedToken = $user->createToken('password-change-only', ['password_change_only'], now()->addMinutes(30))->plainTextToken;

            return response()->json([
                'message' => 'Vous devez changer votre mot de passe avant de continuer.',
                'must_change_password' => true,
                'access_token' => $scopedToken,
                'token_type' => 'Bearer',
                'user' => new UserResource($user),
            ], 202);
        }

        $user->load('organisation');

        // A super_admin whose organisation hasn't completed the first-login
        // onboarding (sector, KPI/risk presets, project description) is
        // gated to /onboarding, same mechanism as the password-change flow.
        if ($user->role === 'super_admin' && $user->organisation && !$user->organisation->onboarding_completed_at) {
            $scopedToken = $user->createToken('onboarding-only', ['onboarding_only'], now()->addHours(2))->plainTextToken;

            return response()->json([
                'message' => "Configurons votre organisation avant de continuer.",
                'requires_onboarding' => true,
                'access_token' => $scopedToken,
                'token_type' => 'Bearer',
                'user' => new UserResource($user),
            ], 202);
        }

        // If 2FA is disabled, return access token directly
        if (!$user->two_factor_enabled) {
            $token = $user->createToken('api-token', ['*'], now()->addHours(24))->plainTextToken;
            event(new Login('sanctum', $user, false));

            return response()->json([
                'message' => 'Login successful',
                'access_token' => $token,
                'token_type' => 'Bearer',
                'user' => new UserResource($user),
            ]);
        }

        // Adaptive 2FA: a device that already completed the OTP challenge once
        // with "remember this device" checked (see TwoFactorController::
        // verify2FACode) skips it here — same full-token issuance as the
        // 2FA-disabled branch above.
        if ($this->trustedDevices->isTrusted($user, $request->input('device_token'))) {
            $token = $user->createToken('api-token', ['*'], now()->addHours(24))->plainTextToken;
            event(new Login('sanctum', $user, false));

            return response()->json([
                'message' => 'Login successful',
                'access_token' => $token,
                'token_type' => 'Bearer',
                'user' => new UserResource($user),
            ]);
        }

        // If 2FA is enabled, send the OTP email and return a short-lived temp token
        $this->twoFactor->generateAndSend($user);
        $tempToken = $user->createToken('2fa-temp', [], now()->addMinutes(5))->plainTextToken;

        return response()->json([
            'message' => '2FA verification required',
            'temp_token' => $tempToken,
            'requires_2fa' => true,
            'user' => new UserResource($user),
        ], 202);
    }

    /**
     * Logout and revoke tokens
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->currentAccessToken()->delete();
        event(new Logout('sanctum', $user));

        return response()->json(['message' => 'Logged out successfully']);
    }

    /**
     * Refresh access token using a refresh token
     */
    public function refresh(Request $request): JsonResponse
    {
        $request->validate([
            'refresh_token' => 'required|string',
        ]);

        // For simplicity, we'll create a new token
        // In production, implement proper refresh token logic
        $user = $request->user();
        
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $token = $user->createToken('api-token', ['*'], now()->addHours(24))->plainTextToken;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
        ]);
    }

    /**
     * Get current authenticated user
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new UserResource($request->user()->load('organisation')),
        ]);
    }

    /**
     * List all active sessions (Sanctum tokens) for the user.
     * Sanctum has no "revoked" flag — a revoked token is simply deleted, so every
     * row returned here is, by definition, still active.
     */
    public function sessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;

        $sessions = $user->tokens()
            ->orderByDesc('last_used_at')
            ->get(['id', 'name', 'last_used_at', 'created_at'])
            ->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'last_used_at' => $token->last_used_at,
                'created_at' => $token->created_at,
                'is_current' => $token->id === $currentTokenId,
            ]);

        return response()->json([
            'sessions' => $sessions,
        ]);
    }

    /**
     * Revoke a specific session
     */
    public function revokeSession(Request $request, $sessionId): JsonResponse
    {
        $user = $request->user();
        $token = $user->tokens()->find($sessionId);

        if (!$token) {
            return response()->json(['error' => 'Session not found'], 404);
        }

        $token->delete();

        return response()->json(['message' => 'Session revoked']);
    }

    /**
     * The authenticated user's own connection history (login/logout/failed attempts).
     * Filterable by action and/or a created_at date range (Settings Priority 8).
     */
    public function auditLogs(Request $request): JsonResponse
    {
        $query = $request->user()->auditLogs();

        if ($request->filled('action')) {
            $query->where('action', $request->string('action'));
        }
        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->date('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->date('to'));
        }

        $logs = $query->orderByDesc('created_at')->paginate($request->get('per_page', 20));

        return response()->json([
            'data' => $logs->items(),
            'meta' => [
                'total' => $logs->total(),
                'per_page' => $logs->perPage(),
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
            ],
        ]);
    }
}
