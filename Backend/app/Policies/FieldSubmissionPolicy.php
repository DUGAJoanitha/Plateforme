<?php

namespace App\Policies;

use App\Models\Activity;
use App\Models\FieldSubmission;
use App\Models\Project;
use App\Models\User;

class FieldSubmissionPolicy
{
    private const FULL_ACCESS_ROLES = ['coordinator', 'se_manager', 'super_admin'];

    /**
     * Governs getSubmissions/getLocationData. field_agent is let through
     * (rows are further scoped to their own submissions in the controller);
     * partner/accountant never reach raw field-collection data directly.
     */
    public function viewAny(User $user, Project $project): bool
    {
        if (in_array($user->role, self::FULL_ACCESS_ROLES, true)) {
            return true;
        }

        return $user->role === 'field_agent' && Activity::where('project_id', $project->id)
            ->where(function ($query) use ($user) {
                $query->where('responsible_id', $user->id)
                    ->orWhereHas('assignees', fn ($q) => $q->where('users.id', $user->id));
            })
            ->exists();
    }

    /**
     * Same role set as validateSubmission's existing 'validate_data' ability —
     * rejecting a submission must never be easier to reach than validating one.
     */
    public function reject(User $user, FieldSubmission $submission): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    /**
     * Governs the project-wide flagged-submissions review screen — narrower
     * than viewAny(): field_agent never sees fraud review data, regardless
     * of whose submission it is.
     */
    public function viewFlagged(User $user, Project $project): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    /**
     * Single-submission detail (FieldController::showSubmission) — a manager
     * reviewing anything, or the field_agent who submitted this exact one,
     * viewing what they sent in. Never another agent's submission, and never
     * the fraud-check detail a plain agent has no business seeing (the
     * controller loads fraudCheckResults regardless of caller, same trade-off
     * viewAny() already accepts for the submissions list).
     */
    public function view(User $user, FieldSubmission $submission): bool
    {
        if (in_array($user->role, self::FULL_ACCESS_ROLES, true)) {
            return true;
        }

        return $user->role === 'field_agent' && $user->id === $submission->agent_id;
    }
}
