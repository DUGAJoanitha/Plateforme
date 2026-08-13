<?php

use App\Models\Project;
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

/**
 * Plan §4.3 — live activity progress/status updates (ActivityProgressUpdated/
 * ActivityStatusChanged), scoped per-project rather than org-wide so a
 * client only subscribes to the one project page it has open. Same access
 * rule as AuthorizesOrganisation::authorizeProject(): same org (or
 * super_admin), and for partner specifically, actual project membership —
 * repeated here rather than reused because that trait is controller-only
 * (relies on abort()), not callable from a channel closure.
 */
Broadcast::channel('project.{projectId}', function (User $user, int $projectId) {
    $project = Project::find($projectId);
    if (!$project) {
        return false;
    }
    if ($project->org_id !== $user->org_id && $user->role !== 'super_admin') {
        return false;
    }
    if ($user->role === 'partner' && !$project->members()->where('users.id', $user->id)->exists()) {
        return false;
    }

    return true;
});
