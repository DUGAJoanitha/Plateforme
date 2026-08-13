<?php

namespace App\Policies;

use App\Models\BudgetReallocationRequest;
use App\Models\User;

/**
 * Plan §6.3 — circuit de réallocation budgétaire. Décision de gestion :
 * demander comme approuver une réallocation relève des mêmes rôles
 * gestionnaires que l'édition d'un projet (coordinator/se_manager/
 * super_admin) — le comptable reste cantonne à la validation des dépenses
 * (ExpensePolicy), le bailleur à la lecture agrégée. Aucun accès existant
 * n'est retiré : ce sont des capacités entièrement nouvelles.
 */
class BudgetReallocationRequestPolicy
{
    public function create(User $user): bool
    {
        return in_array($user->role, ['coordinator', 'se_manager', 'super_admin'], true);
    }

    public function decide(User $user, BudgetReallocationRequest $request): bool
    {
        return in_array($user->role, ['coordinator', 'se_manager', 'super_admin'], true);
    }
}
