<?php

namespace App\Policies;

use App\Models\ProjectFunder;
use App\Models\User;

/**
 * Plan §B.6 — gestion du plan de financement : mêmes rôles gestionnaires que
 * la réallocation budgétaire (BudgetReallocationRequestPolicy) — le
 * comptable reste cantonné à la finance opérationnelle (dépenses), pas à la
 * structure du financement ; le bailleur (partner) est scopé en lecture par
 * authorizeProject()/project_user, jamais géré ici.
 */
class ProjectFunderPolicy
{
    private const MANAGER_ROLES = ['coordinator', 'se_manager', 'super_admin'];

    public function viewAny(User $user): bool
    {
        return in_array($user->role, [...self::MANAGER_ROLES, 'accountant', 'partner'], true);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    public function update(User $user, ProjectFunder $projectFunder): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    public function delete(User $user, ProjectFunder $projectFunder): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }
}
