<?php

namespace App\Policies;

use App\Models\LogframeEntry;
use App\Models\Project;
use App\Models\User;

/**
 * The Cadre Logique module follows the same role model as Risk/Assumption:
 * strictly coordinator/se_manager/super_admin. partner never reaches this
 * policy — composing the results chain is a management activity.
 */
class LogframeEntryPolicy
{
    private const FULL_ACCESS_ROLES = ['coordinator', 'se_manager', 'super_admin'];

    public function viewAny(User $user, Project $project): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function view(User $user, LogframeEntry $entry): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function create(User $user, Project $project): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function update(User $user, LogframeEntry $entry): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function delete(User $user, LogframeEntry $entry): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }
}
