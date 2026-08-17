<?php

namespace App\Policies;

use App\Models\FunderAccountCode;
use App\Models\User;

/**
 * Contrairement à ProjectFunderPolicy (structuration du financement,
 * réservée aux gestionnaires), le plan comptable est explicitement une
 * tâche du comptable dans le cahier des charges ("le Comptable... insère...
 * le plan comptable spécifique imposé par le bailleur") — accountant est
 * donc inclus ici en plus des rôles gestionnaires habituels, pas à leur place.
 */
class FunderAccountCodePolicy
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

    public function delete(User $user, FunderAccountCode $accountCode): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }
}
