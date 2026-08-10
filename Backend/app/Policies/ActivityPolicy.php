<?php

namespace App\Policies;

use App\Models\Activity;
use App\Models\User;

class ActivityPolicy
{
    private const MANAGER_ROLES = ['coordinator', 'se_manager', 'super_admin'];

    /**
     * General field edits (name, description, dates, status) — managers only.
     */
    public function update(User $user, Activity $activity): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    /**
     * Assigning/reassigning who works on this activity — managers only,
     * never the assignees themselves.
     */
    public function assign(User $user, Activity $activity): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    /**
     * The % advancement alone — broader than update(): a manager, or anyone
     * actually assigned to the activity (single responsible_id or the
     * activity_user pivot), can move their own work forward.
     */
    public function updateProgress(User $user, Activity $activity): bool
    {
        if (in_array($user->role, self::MANAGER_ROLES, true)) {
            return true;
        }

        return $activity->responsible_id === $user->id
            || $activity->assignees()->where('users.id', $user->id)->exists();
    }

    public function delete(User $user, Activity $activity): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }
}
