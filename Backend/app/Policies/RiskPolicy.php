<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\Risk;
use App\Models\User;

/**
 * The Risk module has no partial/conditional access for any role — unlike
 * KPI/Field (where field_agent gets scoped read access), risk management is
 * strictly a coordinator/se_manager/super_admin activity. partner gets an
 * aggregate-only view through a dedicated endpoint instead (see
 * RiskController::summary), never this Policy's permissions.
 */
class RiskPolicy
{
    private const FULL_ACCESS_ROLES = ['coordinator', 'se_manager', 'super_admin'];

    public function viewAny(User $user, Project $project): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    /**
     * The aggregate-only replacement for partner (Priority 4) — a plain
     * count, never individual risk detail. Full-access roles can reach it
     * too (a subset of what they already see via index/view), but
     * accountant/field_agent remain blocked, same as everywhere else in
     * this module.
     */
    public function viewSummary(User $user, Project $project): bool
    {
        return in_array($user->role, [...self::FULL_ACCESS_ROLES, 'partner'], true);
    }

    public function view(User $user, Risk $risk): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function create(User $user, Project $project): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function update(User $user, Risk $risk): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function delete(User $user, Risk $risk): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }
}
