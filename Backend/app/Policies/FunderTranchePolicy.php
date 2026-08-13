<?php

namespace App\Policies;

use App\Models\FunderTranche;
use App\Models\User;

/**
 * Plan §B.6 — création/suppression d'une tranche : mêmes rôles gestionnaires
 * que le plan de financement (ProjectFunderPolicy). Enregistrer un versement
 * REÇU est en revanche ouvert au comptable aussi (recordReceipt) — c'est un
 * constat financier ("l'argent est arrivé"), la même nature d'action que
 * valider une dépense, pas une décision de structuration du financement.
 */
class FunderTranchePolicy
{
    private const MANAGER_ROLES = ['coordinator', 'se_manager', 'super_admin'];

    public function create(User $user): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    public function update(User $user, FunderTranche $tranche): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    public function recordReceipt(User $user, FunderTranche $tranche): bool
    {
        return in_array($user->role, [...self::MANAGER_ROLES, 'accountant'], true);
    }

    public function delete(User $user, FunderTranche $tranche): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }
}
