<?php

namespace App\Policies;

use App\Models\Expense;
use App\Models\User;

/**
 * Séparation des rôles, en 2 étapes : le coordinateur/responsable S&E/agent
 * terrain soumettent une dépense ; le COORDINATEUR approuve seul son
 * opportunité opérationnelle (approve(), depuis 'pending' uniquement) ; le
 * COMPTABLE valide ensuite seul sa conformité et la paie (validate(), depuis
 * 'coordinator_approved' uniquement, jamais directement depuis 'pending' —
 * validate() vérifie explicitement le statut, pas seulement le rôle, pour
 * qu'il soit techniquement impossible de payer une dépense qui n'est pas
 * passée par l'approbation du coordinateur en premier). reject() suit la
 * même logique : chaque rôle ne peut rejeter que depuis l'étape qu'il détient.
 *
 * Ceci remplace la règle précédente ("le comptable est le SEUL rôle
 * autorisé à valider/rejeter, jamais le coordinateur"), elle-même une
 * simplification d'un ancien système à paliers avec validation DG. Décision
 * produit explicite : réintroduire une 2e paire d'yeux (opportunité vs
 * conformité), sans réintroduire la complexité à 3 paliers de l'ancien
 * système.
 *
 * field_agent can create (they're the one actually incurring field-level
 * expenses — transport, small purchases) but viewAny() for that role is
 * scoped by FinanceController::expenses() to their own submitted_by rows
 * only, never the full project ledger a manager sees.
 */
class ExpensePolicy
{
    /**
     * Read access, mirrors BudgetLinePolicy::viewAny (pending queue +
     * history). partner (Bailleur) also has read access, but scoped by
     * FinanceController::expenses() to 'validated' expenses on projects
     * they actually fund only — never the in-flight approval queue, and
     * never a project they don't fund (see FinanceController::expenses()
     * for the exact filtering, since it can't be expressed as a per-row
     * ability alone without loading every row first).
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['accountant', 'coordinator', 'se_manager', 'super_admin', 'field_agent', 'partner'], true);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, ['coordinator', 'se_manager', 'super_admin', 'field_agent'], true);
    }

    /**
     * Step 1 — the coordinator's opportunity sign-off. Strictly the
     * coordinator role (not se_manager/super_admin — explicit product
     * decision, unlike most other management actions in this codebase
     * which group the two) and strictly from 'pending': once a second
     * approval already happened, this ability no longer applies to it.
     *
     * A coordinator can also be the one who *submitted* the expense
     * (ExpensePolicy::create includes coordinator) — approving their own
     * submission would defeat the whole point of the 2-step separation, so
     * this is excluded even though the role check alone would allow it.
     */
    public function approve(User $user, Expense $expense): bool
    {
        return $user->role === 'coordinator'
            && $expense->status === 'pending'
            && $expense->submitted_by !== $user->id;
    }

    /**
     * Step 2 — the accountant's compliance + payment sign-off. Gated on
     * status as much as role: an accountant literally cannot call this on
     * a still-'pending' expense, which is the technical enforcement of
     * "no payment without a prior coordinator approval" the security rule
     * asks for.
     */
    public function validate(User $user, Expense $expense): bool
    {
        return $user->role === 'accountant' && $expense->status === 'coordinator_approved';
    }

    public function reject(User $user, Expense $expense): bool
    {
        return ($user->role === 'coordinator' && $expense->status === 'pending' && $expense->submitted_by !== $user->id)
            || ($user->role === 'accountant' && $expense->status === 'coordinator_approved');
    }
}
