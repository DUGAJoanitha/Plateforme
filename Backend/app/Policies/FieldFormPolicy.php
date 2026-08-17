<?php

namespace App\Policies;

use App\Models\Activity;
use App\Models\FieldForm;
use App\Models\Project;
use App\Models\User;

class FieldFormPolicy
{
    private const FULL_ACCESS_ROLES = ['coordinator', 'se_manager', 'super_admin'];

    public function viewAny(User $user, Project $project): bool
    {
        if (in_array($user->role, self::FULL_ACCESS_ROLES, true)) {
            return true;
        }

        return $user->role === 'field_agent' && $this->hasAssignedActivity($user, $project->id);
    }

    public function view(User $user, FieldForm $form): bool
    {
        if (in_array($user->role, self::FULL_ACCESS_ROLES, true)) {
            return true;
        }

        return $user->role === 'field_agent' && $this->hasAssignedActivity($user, $form->project_id);
    }

    public function create(User $user, Project $project): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function update(User $user, FieldForm $form): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    /**
     * Field data submission is a field_agent-only action — no exceptions,
     * not even for coordinator/se_manager/super_admin. Submission belongs
     * strictly to the mobile/field-agent workflow.
     */
    public function submitData(User $user, FieldForm $form): bool
    {
        return $user->role === 'field_agent';
    }

    /**
     * Mirrors MyWorkController::tasks() / FieldController::submitData() — an
     * activity can be "assigned" to an agent either as the sole
     * responsible_id or via the activity_user pivot (multi-assignee).
     * Checking responsible_id alone would hide every form from an agent the
     * app itself already shows this activity to.
     */
    private function hasAssignedActivity(User $user, int $projectId): bool
    {
        return Activity::where('project_id', $projectId)
            ->where(function ($query) use ($user) {
                $query->where('responsible_id', $user->id)
                    ->orWhereHas('assignees', fn ($q) => $q->where('users.id', $user->id));
            })
            ->exists();
    }
}
