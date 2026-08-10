<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/**
 * Private channels for real-time notifications (Laravel Reverb). Every
 * channel here is user- or org-scoped — no channel is left open to any
 * authenticated user regardless of tenant.
 */

/**
 * A user's own notification feed. Only that exact user may subscribe —
 * nobody, not even a super_admin, listens on someone else's personal channel.
 */
Broadcast::channel('user.{userId}', function (User $user, int $userId) {
    return $user->id === $userId;
});

/**
 * Organisation-wide broadcasts (e.g. team-level presence/activity). Scoped to
 * members of that exact organisation; super_admin sees every org (mirrors
 * AuthorizesOrganisation::authorizeProject()'s multi-tenant rule).
 */
Broadcast::channel('organisation.{orgId}', function (User $user, int $orgId) {
    return $user->org_id === $orgId || $user->role === 'super_admin';
});
