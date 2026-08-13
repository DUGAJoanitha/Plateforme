<?php

namespace App\Policies;

use App\Models\TreasuryJournal;
use App\Models\User;

/**
 * Plan §B.8 — gestion des journaux de trésorerie : mêmes rôles gestionnaires
 * que le plan de financement (ProjectFunderPolicy). Lecture ouverte en plus
 * au comptable (c'est lui qui choisit le journal à la soumission d'une
 * dépense et suit les soldes au quotidien).
 */
class TreasuryJournalPolicy
{
    private const MANAGER_ROLES = ['coordinator', 'se_manager', 'super_admin'];

    public function viewAny(User $user): bool
    {
        return in_array($user->role, [...self::MANAGER_ROLES, 'accountant'], true);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    public function update(User $user, TreasuryJournal $journal): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }

    public function delete(User $user, TreasuryJournal $journal): bool
    {
        return in_array($user->role, self::MANAGER_ROLES, true);
    }
}
