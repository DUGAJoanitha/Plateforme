<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\UserResource;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group 🚀 Onboarding
 *
 * First-login setup for a super_admin whose organisation hasn't been
 * configured yet (sector, KPI/risk presets, vocabulary). See AuthController::login,
 * which gates access to everything except these two routes until it's done.
 */
class OnboardingController extends \App\Http\Controllers\Controller
{
    /**
     * The sector options to render as cards, plus whether onboarding is
     * still pending for the current user's organisation.
     */
    public function status(Request $request): JsonResponse
    {
        $org = $request->user()->organisation;

        return response()->json([
            'data' => [
                'pending' => $org && !$org->onboarding_completed_at,
                'sectors' => collect(config('sectors.options'))->map(fn ($preset, $key) => [
                    'key' => $key,
                    'label' => $preset['label'],
                ])->values(),
            ],
        ]);
    }

    /**
     * Complete onboarding: record the sector choice (and free-text
     * description for "autre" / the natural-language project description),
     * derive the sector's suggested vocabulary/KPI templates/risk categories
     * into settings_json, mark onboarding done, and issue the full access
     * token — same hand-off pattern as PasswordResetController::changePassword.
     */
    public function complete(Request $request): JsonResponse
    {
        $sectors = array_keys(config('sectors.options'));

        $validated = $request->validate([
            'sector' => ['required', Rule::in($sectors)],
            'sector_description' => 'nullable|string|max:2000',
            'project_description' => 'nullable|string|max:4000',
        ]);

        $user = $request->user();
        $org = $user->organisation;

        if (!$org) {
            abort(422, "Aucune organisation associée à ce compte.");
        }

        $preset = config('sectors.options')[$validated['sector']];

        $org->update([
            'sector' => $validated['sector'],
            'sector_description' => $validated['sector_description'] ?? null,
            'project_description_draft' => $validated['project_description'] ?? null,
            'onboarding_completed_at' => now(),
            'settings_json' => array_merge($org->settings_json ?? [], [
                'vocabulary' => ['beneficiary_label' => $preset['beneficiary_label']],
                'suggested_kpi_templates' => $preset['kpi_templates'],
                'suggested_risk_categories' => $preset['risk_categories'],
            ]),
        ]);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'onboarding_completed',
            'model_type' => \App\Models\Organisation::class,
            'model_id' => $org->id,
            'changes' => ['sector' => $validated['sector']],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // The caller only held an onboarding_only token — revoke it and
        // issue the full access token so the client can move to the dashboard.
        $user->currentAccessToken()?->delete();
        $token = $user->createToken('api-token', ['*'], now()->addHours(24))->plainTextToken;

        return response()->json([
            'message' => 'Organisation configurée avec succès.',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'redirect_to' => '/dashboard',
            'user' => new UserResource($user->load('organisation')),
        ]);
    }
}
