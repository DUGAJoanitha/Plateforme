<?php

namespace App\Policies;

use App\Models\FunderEligibilityRule;
use App\Models\User;

/**
 * Même famille que FunderAccountCodePolicy : le comptable définit les règles
 * bailleur au même titre que le plan comptable, aux côtés des rôles
 * gestionnaires habituels.
 */
class FunderEligibilityRulePolicy
{
    private const MANAGER_ROLES = ['coordinator', 'se_manager', 'accountant', 'super_admin'];

    public function viewAny(User $user): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    public function delete(User $user, FunderEligibilityRule $rule): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }
}
