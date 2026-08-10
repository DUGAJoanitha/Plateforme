<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\UserResource;
use App\Models\User;
use App\Notifications\UserInvitedNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * @group 👤 Utilisateurs
 *
 * Gestion des utilisateurs au sein d'une organisation (invitation, rôle, activation).
 */
class UserController extends \App\Http\Controllers\Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', User::class);

        $actor = $request->user();

        $query = User::query()->with('organisation');

        if ($actor->role !== 'super_admin') {
            $query->where('org_id', $actor->org_id);
        } elseif ($request->has('org_id')) {
            $query->where('org_id', $request->org_id);
        }

        if ($request->has('role')) {
            $query->where('role', $request->role);
        }

        $users = $query->paginate($request->get('per_page', 15));

        return response()->json([
            'data' => UserResource::collection($users),
            'meta' => [
                'total' => $users->total(),
                'per_page' => $users->perPage(),
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', User::class);

        $actor = $request->user();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'role' => ['required', Rule::in(['super_admin', 'coordinator', 'se_manager', 'field_agent', 'accountant', 'partner'])],
            'phone' => 'nullable|string|max:30',
        ]);

        // This app is single-organisation, not a multi-tenant SaaS (the only
        // org is created once during super_admin onboarding) — a created user
        // always belongs to the same organisation as the admin creating them.
        // org_id is therefore never accepted from the client; it's never
        // false to trust the actor's own org_id here.
        $validated['org_id'] = $actor->org_id;

        // Only super_admin may create another super_admin account.
        if ($validated['role'] === 'super_admin' && $actor->role !== 'super_admin') {
            abort(403, 'Seul un super_admin peut créer un compte super_admin.');
        }

        // The temporary password is never chosen by the admin (never typed
        // into the invite form, never visible in the UI/logs) — generated
        // here and emailed directly to the new member, who must replace it
        // on first login (must_change_password below).
        $temporaryPassword = Str::password(16);
        $validated['password'] = $temporaryPassword;
        $validated['must_change_password'] = true;

        $user = User::create($validated);

        $user->notify(new UserInvitedNotification($temporaryPassword));

        return response()->json([
            'message' => 'Utilisateur créé avec succès — ses identifiants de connexion lui ont été envoyés par e-mail.',
            'data' => new UserResource($user->load('organisation')),
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->authorize('update', $user);

        $actor = $request->user();

        // UserPolicy::update() also lets a user reach this endpoint purely
        // to edit themselves (Settings > Profil/Sécurité/Notifications, open
        // to every role) — that self-service path must never accept role/
        // is_active, or any authenticated user could self-promote/reactivate
        // through their own profile form. Only actual admin authority over
        // the target (super_admin, or coordinator managing their own org)
        // may touch those two fields.
        $hasAdminAuthority = $actor->role === 'super_admin'
            || ($actor->role === 'coordinator' && $actor->org_id === $user->org_id);

        $rules = [
            'name' => 'string|max:255',
            'email' => ['string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => 'nullable|string|max:30',
            'bio' => 'nullable|string',
            'avatar_url' => 'nullable|string',
            'notification_preferences' => 'nullable|array',
        ];

        if ($hasAdminAuthority) {
            $rules['is_active'] = 'boolean';
            $rules['role'] = [Rule::in(['super_admin', 'coordinator', 'se_manager', 'field_agent', 'accountant', 'partner'])];
        }

        $validated = $request->validate($rules);

        if (isset($validated['role']) && $validated['role'] === 'super_admin' && $actor->role !== 'super_admin') {
            abort(403, 'Seul un super_admin peut attribuer le rôle super_admin.');
        }

        $user->update($validated);

        return response()->json([
            'message' => 'Utilisateur mis à jour',
            'data' => new UserResource($user->fresh('organisation')),
        ]);
    }

    /**
     * Deactivate a user (revokes access without erasing their history/relations).
     */
    public function destroy(User $user): JsonResponse
    {
        $this->authorize('delete', $user);

        $user->update(['is_active' => false]);
        $user->tokens()->delete();

        return response()->json([
            'message' => 'Utilisateur désactivé',
        ]);
    }
}
