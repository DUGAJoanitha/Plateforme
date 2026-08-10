<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Jobs\GenerateBudgetSuggestionsJob;
use App\Models\BudgetLine;
use App\Models\BudgetSuggestion;
use App\Models\Expense;
use App\Models\FinancialAuditLog;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinanceController extends \App\Http\Controllers\Controller
{
    use AuthorizesOrganisation;

    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /**
     * Get all budget lines for a project
     */
    public function budgets(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        // viewCategories (not viewAny): a field agent submitting an expense
        // needs this list too, to pick which category it belongs to.
        $this->authorize('viewCategories', BudgetLine::class);

        $budgets = $project->budgetLines()
            ->with('expenses')
            ->get()
            ->map(fn($budget) => [
                'id' => $budget->id,
                'category' => $budget->category,
                'allocated' => $budget->allocated,
                'spent' => $budget->spent,
                'balance' => $budget->getBalance(),
                'consumption_percentage' => $budget->getConsumptionPercentage(),
                'overrun_percentage' => round($budget->getOverrunPercentage(), 1),
                'alert_threshold' => $budget->alert_threshold,
                'should_alert' => $budget->shouldTriggerAlert(),
                'expenses_count' => $budget->expenses()->count(),
            ]);

        return response()->json([
            'data' => $budgets,
            'summary' => [
                'total_allocated' => $project->budgetLines()->sum('allocated'),
                'total_spent' => $project->budgetLines()->sum('spent'),
                'total_balance' => $project->budgetLines()->sum('allocated') - $project->budgetLines()->sum('spent'),
            ],
        ]);
    }

    /**
     * Create a budget line
     */
    public function storeBudget(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', BudgetLine::class);

        $validated = $request->validate([
            'category' => 'required|string|max:100',
            'description' => 'nullable|string',
            'allocated' => 'required|numeric|min:0',
            // No 'required' — the DB column already defaults to 90 (see
            // create_budget_lines_table migration) when this is omitted.
            'alert_threshold' => 'nullable|numeric|between:0,100',
        ]);

        $budget = $project->budgetLines()->create($validated)->refresh();

        return response()->json([
            'message' => 'Budget line created',
            'data' => $budget,
        ], 201);
    }

    /**
     * GET /v1/projects/{project}/finance/suggestions — read-only list of
     * pending AI suggestions, safe to call on every page load (unlike
     * generate-suggestions below, this never creates/deletes anything).
     */
    public function budgetSuggestions(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', BudgetLine::class);

        return response()->json([
            'data' => BudgetSuggestion::where('project_id', $project->id)->where('status', 'pending')->get(),
        ]);
    }

    /**
     * POST /v1/projects/{project}/finance/generate-suggestions — also the
     * "Régénérer l'estimation IA" button. Clears previous *pending*
     * suggestions before generating fresh ones; already accepted/rejected/
     * modified suggestions are left alone as history.
     */
    public function generateBudgetSuggestions(Project $project, AIService $aiService): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', BudgetLine::class);

        BudgetSuggestion::where('project_id', $project->id)->where('status', 'pending')->delete();

        try {
            (new GenerateBudgetSuggestionsJob($project->id))->handle($aiService);
        } catch (\App\Exceptions\ProjectTypeRequiredException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'data' => BudgetSuggestion::where('project_id', $project->id)->where('status', 'pending')->get(),
        ]);
    }

    /**
     * POST /v1/budget-suggestions/{suggestion}/accept — creates the real
     * BudgetLine. Accepting with an overridden category/amount marks the
     * suggestion 'modified' instead of 'accepted', so the distinction in the
     * status enum is meaningful, not decorative.
     */
    public function acceptBudgetSuggestion(Request $request, BudgetSuggestion $suggestion): JsonResponse
    {
        $this->authorizeProject($suggestion->project);
        $this->authorize('create', BudgetLine::class);

        if ($suggestion->status !== 'pending') {
            abort(422, 'Cette suggestion a déjà été traitée.');
        }

        $validated = $request->validate([
            'category' => 'nullable|string|max:100',
            'suggested_amount' => 'nullable|numeric|min:0',
        ]);

        $finalCategory = $validated['category'] ?? $suggestion->category;
        $finalAmount = $validated['suggested_amount'] ?? (float) $suggestion->suggested_amount;
        $wasModified = $finalCategory !== $suggestion->category || $finalAmount !== (float) $suggestion->suggested_amount;

        $budgetLine = $suggestion->project->budgetLines()->create([
            'category' => $finalCategory,
            'allocated' => $finalAmount,
        ])->refresh();

        $suggestion->update(['status' => $wasModified ? 'modified' : 'accepted']);

        return response()->json([
            'message' => 'Ligne budgétaire créée à partir de la suggestion IA',
            'data' => $budgetLine,
        ], 201);
    }

    /**
     * POST /v1/budget-suggestions/{suggestion}/reject — nothing created.
     */
    public function rejectBudgetSuggestion(BudgetSuggestion $suggestion): JsonResponse
    {
        $this->authorizeProject($suggestion->project);
        $this->authorize('create', BudgetLine::class);

        if ($suggestion->status !== 'pending') {
            abort(422, 'Cette suggestion a déjà été traitée.');
        }

        $suggestion->update(['status' => 'rejected']);

        return response()->json(['message' => 'Suggestion rejetée']);
    }

    /**
     * Submit an expense
     */
    public function submitExpense(Request $request, Project $project, BudgetLine $budget): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', Expense::class);
        if ($budget->project_id !== $project->id) abort(404);

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'required|string',
            'proof_file' => 'nullable|file|mimes:pdf,jpg,png,xlsx',
        ]);

        // A submission that would exceed the line's remaining balance is
        // never blocked outright — the cahier des charges wants the app to
        // DETECT and report the overrun, not silently prevent the member
        // from even asking; it's still the accountant's call to accept or
        // reject it (see validateExpense()'s own detection once the amount
        // actually lands in spent).
        $wouldExceedAllocation = $budget->spent + $validated['amount'] > $budget->allocated;

        // Handle file upload
        $proofUrl = null;
        if ($request->hasFile('proof_file')) {
            $proofUrl = $request->file('proof_file')->store('expenses', 'public');
        }

        // Informational only: crossing this threshold never restricts or grants
        // validation authority (that belongs solely to the accountant role) —
        // it only decides whether the coordinator gets cc'd for information.
        $threshold = $project->organisation->getExpenseValidationThreshold();
        $requiresCoordinatorNotification = $validated['amount'] >= $threshold;

        $expense = $budget->expenses()->create([
            'amount' => $validated['amount'],
            'description' => $validated['description'],
            'proof_url' => $proofUrl,
            'submitted_by' => $request->user()->id,
            'status' => 'pending',
            'requires_coordinator_notification' => $requiresCoordinatorNotification,
        ])->refresh();

        $this->notifications->notifyOrgRoles(
            $project,
            ['accountant'],
            'budget_alert',
            'Nouvelle dépense à valider',
            "Une dépense de {$expense->amount} sur \"{$budget->category}\" ({$project->name}) est en attente de votre validation.",
            "/finance?project={$project->id}&budget_line={$budget->id}",
            ['expense_id' => $expense->id, 'project_id' => $project->id]
        );

        if ($requiresCoordinatorNotification) {
            $this->notifications->notifyOrgRoles(
                $project,
                ['coordinator'],
                'budget_alert',
                'Dépense notable soumise (pour information)',
                "Une dépense de {$expense->amount} sur \"{$budget->category}\" ({$project->name}) dépasse le seuil de {$threshold}. "
                    . 'Ceci est une information : seul le comptable peut la valider ou la rejeter.',
                "/finance?project={$project->id}&budget_line={$budget->id}",
                ['expense_id' => $expense->id, 'project_id' => $project->id]
            );
        }

        if ($wouldExceedAllocation) {
            $this->notifications->notifyOrgRoles(
                $project,
                ['coordinator', 'accountant'],
                'budget_alert',
                'Dépassement budgétaire détecté',
                "La dépense de {$expense->amount} soumise sur \"{$budget->category}\" ({$project->name}) dépasse le solde disponible "
                    . "({$budget->getBalance()} FCFA) de cette ligne budgétaire — décision du comptable requise.",
                "/finance?project={$project->id}&budget_line={$budget->id}",
                ['expense_id' => $expense->id, 'project_id' => $project->id]
            );
        }

        $this->logFinancialAction($expense, 'submitted', $request->user());

        return response()->json([
            'message' => 'Expense submitted for validation',
            'data' => $expense,
        ], 201);
    }

    /**
     * Validate an expense (by manager)
     */
    public function validateExpense(Request $request, Project $project, Expense $expense): JsonResponse
    {
        $this->authorizeProject($project);
        if ($expense->budgetLine->project_id !== $project->id) abort(404);
        $this->authorize('validate', $expense);

        $validated = $request->validate([
            'comment' => 'nullable|string',
        ]);

        $expense->validate($request->user());
        $this->logFinancialAction($expense, 'validated', $request->user(), $validated['comment'] ?? null);

        // Update budget spent amount
        $budget = $expense->budgetLine;
        $budget->update(['spent' => $budget->spent + $expense->amount]);

        // Two distinct severities were previously collapsed into the same
        // generic wording regardless of whether the line was merely nearing
        // its alert_threshold (e.g. 92%) or genuinely over its allocation
        // (e.g. 125%) — the cahier des charges' own example ("Dépassement
        // budgétaire détecté") is specifically the latter, more urgent case.
        if ($budget->isOverBudget()) {
            $this->notifications->notifyOrgRoles(
                $project,
                ['coordinator', 'accountant'],
                'budget_alert',
                'Dépassement budgétaire détecté',
                "La ligne budgétaire \"{$budget->category}\" du projet \"{$project->name}\" dépasse son budget alloué de {$budget->getOverrunPercentage()}% ({$budget->spent}/{$budget->allocated} FCFA).",
                "/finance?project={$project->id}&budget_line={$budget->id}",
                ['budget_line_id' => $budget->id, 'project_id' => $project->id]
            );
        } elseif ($budget->shouldTriggerAlert()) {
            $this->notifications->notifyOrgRoles(
                $project,
                ['coordinator', 'accountant'],
                'budget_alert',
                'Alerte de dépassement budgétaire',
                "La ligne budgétaire \"{$budget->category}\" du projet \"{$project->name}\" a atteint {$budget->getConsumptionPercentage()}% de consommation.",
                "/finance?project={$project->id}&budget_line={$budget->id}",
                ['budget_line_id' => $budget->id, 'project_id' => $project->id]
            );
        }

        return response()->json([
            'message' => 'Expense validated',
            'data' => $expense,
        ]);
    }

    /**
     * Reject an expense
     */
    public function rejectExpense(Request $request, Project $project, Expense $expense): JsonResponse
    {
        $this->authorizeProject($project);
        if ($expense->budgetLine->project_id !== $project->id) abort(404);
        $this->authorize('reject', $expense);

        $validated = $request->validate([
            'reason' => 'required|string',
        ]);

        $expense->reject($request->user());
        $this->logFinancialAction($expense, 'rejected', $request->user(), $validated['reason']);

        return response()->json([
            'message' => 'Expense rejected',
            'data' => $expense,
        ]);
    }

    private function logFinancialAction(Expense $expense, string $action, User $user, ?string $notes = null): void
    {
        FinancialAuditLog::create([
            'expense_id' => $expense->id,
            'performed_by' => $user->id,
            'action' => $action,
            'notes' => $notes,
        ]);
    }

    /**
     * List expenses for a project — feeds the "pending validation" queue and
     * the per-budget-line validated/rejected history in the frontend.
     * Optional filters: ?status=pending|validated|rejected, ?budget_line_id=
     */
    public function expenses(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', Expense::class);

        $query = Expense::whereHas('budgetLine', fn ($q) => $q->where('project_id', $project->id))
            // allocated/spent included so the frontend can flag, live, a
            // pending expense that would exceed the line's current balance.
            ->with(['budgetLine:id,category,project_id,allocated,spent', 'submitter:id,name', 'validator:id,name']);

        // A field agent only ever sees their own submitted expenses — never
        // the full project ledger a coordinator/se_manager/accountant sees.
        if ($request->user()->role === 'field_agent') {
            $query->where('submitted_by', $request->user()->id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('budget_line_id')) {
            $query->where('budget_line_id', $request->integer('budget_line_id'));
        }

        $expenses = $query->latest()->get();

        // CDC: le coordinateur/responsable S&E voit les montants et alertes
        // budgétaires, mais pas le détail des factures (justificatif) ni le
        // motif détaillé (susceptible de nommer un prestataire) — réservés
        // au comptable/super_admin.
        if (in_array($request->user()->role, ['coordinator', 'se_manager'], true)) {
            $expenses->each->makeHidden(['proof_url', 'description']);
        }

        return response()->json(['data' => $expenses]);
    }

    /**
     * Get financial summary
     */
    public function summary(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewSummary', BudgetLine::class);

        $budgets = $project->budgetLines()->get();
        $totalAllocated = $budgets->sum('allocated');
        $totalSpent = $budgets->sum('spent');

        $budgetsByCategory = $budgets->groupBy('category')->map(fn($group) => [
            'category' => $group->first()->category,
            'allocated' => $group->sum('allocated'),
            'spent' => $group->sum('spent'),
            'percentage' => $group->sum('allocated') > 0 ? ($group->sum('spent') / $group->sum('allocated')) * 100 : 0,
        ]);

        // Écart budgétaire : % de dépassement du projet dans son ensemble
        // (au-delà de 100% de consommation) — ex. "dépasse son budget de 12%".
        $overrunPercentage = $totalAllocated > 0 && $totalSpent > $totalAllocated
            ? round((($totalSpent - $totalAllocated) / $totalAllocated) * 100, 1)
            : 0;

        // Délai de validation des dépenses : moyenne (heures) entre soumission
        // et traitement (validée ou rejetée), globale et pour les dépenses
        // au-dessus du seuil de validation notable de l'organisation.
        $budgetLineIds = $budgets->pluck('id');
        $processedExpenses = \App\Models\Expense::whereIn('budget_line_id', $budgetLineIds)
            ->whereNotNull('validated_at')
            ->get(['amount', 'created_at', 'validated_at']);
        $avgValidationDelayHours = $processedExpenses->count()
            ? round($processedExpenses->avg(fn ($e) => abs($e->created_at->diffInHours($e->validated_at))), 1)
            : null;
        $threshold = $project->organisation->getExpenseValidationThreshold();
        $aboveThreshold = $processedExpenses->where('amount', '>=', $threshold);
        $avgValidationDelayHoursAboveThreshold = $aboveThreshold->count()
            ? round($aboveThreshold->avg(fn ($e) => abs($e->created_at->diffInHours($e->validated_at))), 1)
            : null;

        return response()->json([
            'summary' => [
                'total_budget' => $totalAllocated,
                'total_spent' => $totalSpent,
                'remaining' => $totalAllocated - $totalSpent,
                'consumption_percentage' => $totalAllocated > 0 ? ($totalSpent / $totalAllocated) * 100 : 0,
                'overrun_percentage' => $overrunPercentage,
                'avg_validation_delay_hours' => $avgValidationDelayHours,
                'avg_validation_delay_hours_above_threshold' => $avgValidationDelayHoursAboveThreshold,
                'validation_threshold' => $threshold,
            ],
            'by_category' => $budgetsByCategory,
            'alert_count' => $budgets->filter(fn($b) => $b->shouldTriggerAlert())->count(),
        ]);
    }

    /**
     * GET /api/v1/projects/{project}/finance/monthly-series
     * Combo widget on finance.vue: monthly validated-expense totals (bars)
     * against the cumulative consumption percentage (line) — the only
     * finance figure genuinely missing from the existing endpoints (summary()
     * is a single snapshot, not a time series).
     */
    public function monthlySeries(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewSummary', BudgetLine::class);

        $totalAllocated = (float) $project->budgetLines()->sum('allocated');
        $budgetLineIds = $project->budgetLines()->pluck('id');

        // startOfMonth() BEFORE subMonths() — subtracting first and clamping
        // after can still land a month off when today is the 29th-31st and
        // the arithmetic overflows past a shorter month before clamping.
        $monthStart = now()->startOfMonth();
        $windowStart = $monthStart->copy()->subMonths(12);
        $cumulativeSpent = (float) Expense::whereIn('budget_line_id', $budgetLineIds)
            ->where('status', 'validated')
            ->whereNotNull('validated_at')
            ->where('validated_at', '<', $windowStart)
            ->sum('amount');

        $validatedByMonth = Expense::whereIn('budget_line_id', $budgetLineIds)
            ->where('status', 'validated')
            ->whereNotNull('validated_at')
            ->where('validated_at', '>=', $windowStart)
            ->get()
            ->groupBy(fn ($e) => $e->validated_at->format('Y-m'));

        $months = collect(range(0, 11))->map(fn ($i) => $monthStart->copy()->subMonths(11 - $i)->format('Y-m'));

        $series = $months->map(function ($month) use ($validatedByMonth, &$cumulativeSpent, $totalAllocated) {
            $monthlySpent = round((float) $validatedByMonth->get($month, collect())->sum('amount'), 2);
            $cumulativeSpent += $monthlySpent;

            return [
                'month' => $month,
                'monthly_spent' => $monthlySpent,
                'cumulative_consumption_percentage' => $totalAllocated > 0
                    ? round(($cumulativeSpent / $totalAllocated) * 100, 1)
                    : 0,
            ];
        });

        return response()->json(['data' => $series->values()]);
    }
}
