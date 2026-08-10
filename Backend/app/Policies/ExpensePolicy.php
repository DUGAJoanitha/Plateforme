<?php

namespace App\Policies;

use App\Models\Expense;
use App\Models\User;

/**
 * Séparation des rôles : le coordinateur/responsable S&E/agent terrain
 * soumettent une dépense, le comptable la valide ou la rejette — jamais la
 * même personne des deux côtés. Final business rule (supersedes the earlier
 * DG-escalation design): the accountant is the ONLY role ever allowed to
 * validate or reject an expense, regardless of its amount, and is NOT
 * allowed to submit one. There is no escalation path to any other role —
 * not even super_admin — for validate/reject specifically. The
 * informational threshold (see Organisation::getExpenseValidationThreshold())
 * only decides whether the coordinator gets a courtesy notification; it
 * never grants them validation authority.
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
     * history). partner (Bailleur) is deliberately EXCLUDED — the CDC
     * limits them to BudgetLinePolicy::viewSummary()'s aggregate figures
     * only, never the raw expense ledger (individual amounts, descriptions,
     * justificatifs).
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['accountant', 'coordinator', 'se_manager', 'super_admin', 'field_agent'], true);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, ['coordinator', 'se_manager', 'super_admin', 'field_agent'], true);
    }

    public function validate(User $user, Expense $expense): bool
    {
        return $user->role === 'accountant';
    }

    public function reject(User $user, Expense $expense): bool
    {
        return $user->role === 'accountant';
    }
}
