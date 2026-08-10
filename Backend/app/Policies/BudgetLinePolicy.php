<?php

namespace App\Policies;

use App\Models\BudgetLine;
use App\Models\User;

/**
 * Role capability for budget lines. Multi-tenant boundary (org scoping) is
 * enforced separately by AuthorizesOrganisation::authorizeProject() in the
 * controller — this policy only decides which roles may act at all.
 */
class BudgetLinePolicy
{
    /**
     * Read access to the full per-line ledger (budgets() line list — real
     * manager-level financial visibility, allocated/spent/balance per
     * category). partner (Bailleur/Partenaire) is deliberately EXCLUDED
     * here — the CDC restricts them to aggregated KPI figures only ("Budget
     * prévu, Consommé %, Graphiques globaux"), never the line-item table —
     * see viewSummary() below for what they do get. field_agent is also
     * NOT included here — see viewCategories() for their much narrower
     * slice (budget line names only, to submit an expense against one).
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['accountant', 'coordinator', 'se_manager', 'super_admin'], true);
    }

    /**
     * FinanceController::summary()/monthlySeries() — aggregate-only figures
     * (totals, consumption %, category rollups, 12-month chart). This is
     * the entirety of what the bailleur is allowed to see per the CDC; they
     * never get viewAny()'s per-line detail or ExpensePolicy's raw ledger.
     */
    public function viewSummary(User $user): bool
    {
        return $this->viewAny($user) || $user->role === 'partner';
    }

    /**
     * FinanceController::budgets() only — a field agent submitting an
     * expense needs to see the project's budget line categories to pick
     * one, nothing more (not spent/allocated trends, not the expense
     * ledger). Everyone who already has full viewAny() naturally has this
     * too. partner does NOT — same reasoning as viewAny() above.
     */
    public function viewCategories(User $user): bool
    {
        return $this->viewAny($user) || $user->role === 'field_agent';
    }

    public function create(User $user): bool
    {
        return in_array($user->role, ['accountant', 'coordinator', 'super_admin'], true);
    }
}
