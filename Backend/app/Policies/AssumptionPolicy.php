<?php

namespace App\Policies;

use App\Models\Assumption;
use App\Models\Project;
use App\Models\User;

/**
 * The Assumption module follows the exact same role model as Risk: strictly
 * coordinator/se_manager/super_admin. partner never reaches this policy —
 * like RiskController::summary, assumptions are a management activity with
 * no partial/aggregate view for other roles.
 */
class AssumptionPolicy
{
    private const FULL_ACCESS_ROLES = ['coordinator', 'se_manager', 'super_admin'];

    public function viewAny(User $user, Project $project): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function view(User $user, Assumption $assumption): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function create(User $user, Project $project): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function update(User $user, Assumption $assumption): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function delete(User $user, Assumption $assumption): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }
}
