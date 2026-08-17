<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Exceptions\ProjectTypeRequiredException;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateBudgetSuggestionsJob;
use App\Models\Activity;
use App\Models\BudgetLine;
use App\Models\BudgetReallocationRequest;
use App\Models\BudgetSuggestion;
use App\Models\Expense;
use App\Models\ExpenseAttachment;
use App\Models\FinancialAuditLog;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use App\Services\FunderEligibilityService;
use App\Services\NotificationService;
use App\Support\Currencies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FinanceController extends Controller
{
    use AuthorizesOrganisation;

    public function __construct(private readonly NotificationService $notifications) {}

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
            ->map(fn ($budget) => [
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
                // Plan §6.3 — blocage optionnel du dépassement (défaut false).
                'enforce_hard_cap' => $budget->enforce_hard_cap,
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
            // Plan §B.9 — code comptable libre, optionnel.
            'account_code' => 'nullable|string|max:20',
            // A3 — fourchette de coût unitaire plausible + KPI d'unités
            // livrées, pour le rapprochement finance <-> terrain (détecteur
            // d'incohérence). Optionnel : sans ça, pas de détection possible
            // pour cette ligne, jamais bloquant.
            'expected_unit_cost_min' => 'nullable|numeric|min:0',
            'expected_unit_cost_max' => 'nullable|numeric|min:0|gte:expected_unit_cost_min',
            'unit_kpi_id' => ['nullable', 'integer', Rule::exists('kpis', 'id')->where('project_id', $project->id)],
            // Hiérarchie Objectif -> Activité -> Ligne budgétaire : le
            // comptable peut, à la création, directement rattacher les
            // activités qui piocheront dans cette ligne (Activity.budget_line_id
            // existait déjà côté activité — ceci n'ajoute que la direction
            // inverse, sans changer la relation elle-même).
            'activity_ids' => 'nullable|array',
            'activity_ids.*' => ['integer', Rule::exists('activities', 'id')->where('project_id', $project->id)],
        ]);

        $activityIds = $validated['activity_ids'] ?? [];
        unset($validated['activity_ids']);
        $validated['enforce_hard_cap'] = $request->boolean('enforce_hard_cap');

        $budget = $project->budgetLines()->create($validated)->refresh();

        if (!empty($activityIds)) {
            Activity::whereIn('id', $activityIds)->update(['budget_line_id' => $budget->id]);
            $this->notifyBudgetLineLinked($project, $budget, $activityIds);
        }

        return response()->json([
            'message' => 'Budget line created',
            'data' => $budget,
        ], 201);
    }

    /**
     * A field agent previously had no way to learn a budget had been
     * allocated to their own activity short of opening the finance module
     * themselves — notifies whoever is actually responsible/assigned on
     * each newly-linked activity, plus the project's oversight roles
     * (coordinator/se_manager), the same "project team" approximation
     * NotificationService::notifyOrgRoles already uses elsewhere.
     */
    private function notifyBudgetLineLinked(Project $project, BudgetLine $budget, array $activityIds): void
    {
        $activities = Activity::whereIn('id', $activityIds)->with('responsible', 'assignees')->get();

        foreach ($activities as $activity) {
            $agentsForThisActivity = collect([$activity->responsible, ...$activity->assignees])->filter()->unique('id');
            foreach ($agentsForThisActivity as $agent) {
                $this->notifications->notifyUser(
                    $agent,
                    'system_message',
                    'Budget alloué à votre activité',
                    "La ligne budgétaire \"{$budget->category}\" ({$budget->allocated} FCFA) a été allouée à votre activité \"{$activity->name}\".",
                    "/field?project={$project->id}",
                    ['budget_line_id' => $budget->id, 'activity_id' => $activity->id, 'project_id' => $project->id]
                );
            }
        }

        $activityNames = $activities->pluck('name')->implode(', ');
        $this->notifications->notifyOrgRoles(
            $project,
            ['coordinator', 'se_manager'],
            'system_message',
            'Nouvelle ligne budgétaire allouée',
            "La ligne \"{$budget->category}\" ({$budget->allocated} FCFA) a été allouée à : {$activityNames} ({$project->name}).",
            "/finance?project={$project->id}&budget_line={$budget->id}",
            ['budget_line_id' => $budget->id, 'project_id' => $project->id]
        );
    }

    /**
     * PUT /v1/projects/{project}/finance/budgets/{budget}
     * Plan §6.3 — bascule "enforce_hard_cap" sur une ligne existante : le
     * gestionnaire active/désactive le blocage des soumissions au-delà de
     * l'enveloppe allouée. Seul ce booléen est modifiable ici (le reste de
     * la ligne se gère via une réallocation, pas par édition directe).
     */
    public function updateBudget(Request $request, Project $project, BudgetLine $budget): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', BudgetLine::class);
        if ($budget->project_id !== $project->id) {
            abort(404);
        }

        $validated = $request->validate([
            'enforce_hard_cap' => 'required|boolean',
            // A3 — même paire optionnelle qu'à la création.
            'expected_unit_cost_min' => 'sometimes|nullable|numeric|min:0',
            'expected_unit_cost_max' => 'sometimes|nullable|numeric|min:0|gte:expected_unit_cost_min',
            'unit_kpi_id' => ['sometimes', 'nullable', 'integer', Rule::exists('kpis', 'id')->where('project_id', $project->id)],
            // Plan §B.9 — code comptable libre, optionnel, sans rapport
            // avec le blocage budgétaire mais porté par la même route pour
            // éviter un endpoint dédié à un seul champ.
            'account_code' => 'sometimes|nullable|string|max:20',
        ]);

        $budget->update($validated);

        return response()->json([
            'message' => $validated['enforce_hard_cap']
                ? 'Blocage budgétaire activé : les soumissions au-delà de l\'enveloppe seront refusées.'
                : 'Blocage budgétaire désactivé : les dépassements seront signalés mais non bloqués.',
            'data' => $budget->fresh(),
        ]);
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
        } catch (ProjectTypeRequiredException $e) {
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
     * B/C — OCR de facture (pré-lecture, jamais une soumission). Reçoit une
     * photo, renvoie le montant/fournisseur/date lus et une ligne budgétaire
     * suggérée — rien n'est enregistré ici, l'utilisateur reste maître de
     * corriger avant de soumettre réellement la dépense via submitExpense().
     * Même rôle-cible que submitExpense() (ExpensePolicy::create) : c'est
     * une aide à la saisie, pas une action financière en soi.
     */
    public function extractInvoice(Request $request, Project $project, AIService $aiService): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', Expense::class);

        $validated = $request->validate([
            'photo' => 'required|file|mimes:jpg,jpeg,png|max:10240',
        ]);

        // Stored only long enough to hand a real path to the vision call —
        // never attached to any Expense, never left behind after this
        // request (the eventual real submission uploads its own proof_file
        // separately, through submitExpense()).
        $tempPath = $validated['photo']->store('invoice-scans-tmp', 'public');

        try {
            $result = $aiService->extractInvoiceData($tempPath, $project->budgetLines()->get(['id', 'category']));
        } finally {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($tempPath);
        }

        return response()->json([
            'data' => $result,
        ]);
    }

    /**
     * Submit an expense
     */
    public function submitExpense(Request $request, Project $project, BudgetLine $budget, FunderEligibilityService $eligibility): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', Expense::class);
        if ($budget->project_id !== $project->id) {
            abort(404);
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'description' => 'required|string',
            'proof_file' => 'nullable|file|mimes:pdf,jpg,png,xlsx',
            // Plan §6.1 — étape 1 : activité optionnelle, adossée au projet
            // (jamais requise — les dépenses restent soumissibles sans).
            'activity_id' => ['nullable', 'integer', Rule::exists('activities', 'id')->where('project_id', $project->id)],
            // Plan §B.7 — devise de paiement, omise = devise du projet
            // (comportement historique implicite, inchangé).
            'currency' => ['nullable', Rule::in(Currencies::CODES)],
            // Plan §B.8 — journal (caisse/banque) d'où sort l'argent, optionnel.
            'journal_id' => ['nullable', 'integer', Rule::exists('treasury_journals', 'id')->where('project_id', $project->id)],
        ]);

        // Plan §B.8 — un journal ne mélange jamais les devises : la dépense
        // doit être dans SA devise pour que son solde reste un simple calcul.
        if (!empty($validated['journal_id'])) {
            $journal = \App\Models\TreasuryJournal::find($validated['journal_id']);
            $expenseCurrency = $validated['currency'] ?? $project->reference_currency;
            if ($journal->currency !== $expenseCurrency) {
                abort(422, "Le journal \"{$journal->name}\" est en {$journal->currency}, différent de la devise de cette dépense ({$expenseCurrency}).");
            }
        }

        // Plan §B.7 — même devise que le projet (le cas par défaut, 100% de
        // l'historique) : convertie immédiatement à taux 1, donc identique à
        // `amount` partout où elle est utilisée (spent, committed, TEF/TEB).
        // Devise différente : la conversion attend le taux que SEUL le
        // comptable fixe, à la validation (voir validateExpense()) — elle
        // ne compte donc pas encore dans les agrégats tant qu'il ne l'a pas
        // fait.
        $currency = $validated['currency'] ?? null;
        $isReferenceCurrency = $currency === null || $currency === $project->reference_currency;
        $exchangeRate = $isReferenceCurrency ? 1.0 : null;
        $amountInReferenceCurrency = $isReferenceCurrency ? $validated['amount'] : null;

        // A submission that would exceed the line's remaining balance is
        // never blocked outright — the cahier des charges wants the app to
        // DETECT and report the overrun, not silently prevent the member
        // from even asking; it's still the accountant's call to accept or
        // reject it (see validateExpense()'s own detection once the amount
        // actually lands in spent).
        //
        // Plan §6.3 — UNIQUEMENT si la ligne a enforce_hard_cap=true : la
        // soumission qui dépasserait l'enveloppe est rejetée (422) au lieu
        // de juste notifier. Défaut false = comportement notificatif actuel
        // conservé pour toutes les lignes existantes. Comparaison en devise
        // de référence uniquement — une dépense en devise étrangère sans
        // taux confirmé n'est pas comparable, elle est donc exclue de cette
        // pré-vérification (le comptable la revoit de toute façon à la
        // validation).
        $wouldExceedAllocation = $isReferenceCurrency
            && $budget->spent + $amountInReferenceCurrency > $budget->allocated;
        if ($wouldExceedAllocation && $budget->enforce_hard_cap) {
            abort(422, "Cette dépense dépasserait le budget alloué de la ligne \"{$budget->category}\" "
                ."(solde disponible : {$budget->getBalance()} FCFA). Une réallocation budgétaire est requise.");
        }

        // Handle file upload
        $proofUrl = null;
        if ($request->hasFile('proof_file')) {
            $proofUrl = $request->file('proof_file')->store('expenses', 'public');
        }

        // Plan de séparation des tâches (ExpensePolicy) : crossing this
        // threshold never restricts or grants approval authority (the
        // coordinator approves every submission regardless of amount) — it
        // only decides whether the accountant gets an early, informational
        // heads-up before the expense even reaches them, so a large payment
        // isn't a surprise once the coordinator has approved it.
        $threshold = $project->organisation->getExpenseValidationThreshold();
        $requiresCoordinatorNotification = $validated['amount'] >= $threshold;

        $expense = $budget->expenses()->create([
            'amount' => $validated['amount'],
            'currency' => $currency,
            'exchange_rate' => $exchangeRate,
            'amount_in_reference_currency' => $amountInReferenceCurrency,
            'journal_id' => $validated['journal_id'] ?? null,
            'description' => $validated['description'],
            'activity_id' => $validated['activity_id'] ?? null,
            'proof_url' => $proofUrl,
            'submitted_by' => $request->user()->id,
            'status' => 'pending',
            'requires_coordinator_notification' => $requiresCoordinatorNotification,
        ])->refresh();

        // Plan §D — règles d'éligibilité bailleur : jamais bloquant, juste
        // une alerte que le comptable voit avant de payer.
        $eligibilityWarnings = $eligibility->evaluate($project, (float) $validated['amount'], $validated['description']);
        if (!empty($eligibilityWarnings)) {
            $expense->update(['eligibility_warnings' => $eligibilityWarnings]);
        }

        // Step 1 of 2 (ExpensePolicy::approve) — the coordinator is the
        // first actor now, not the accountant.
        $this->notifications->notifyOrgRoles(
            $project,
            ['coordinator'],
            'budget_alert',
            "Nouvelle dépense à approuver",
            "Une dépense de {$expense->amount} sur \"{$budget->category}\" ({$project->name}) est en attente de votre approbation d'opportunité.",
            "/finance?project={$project->id}&budget_line={$budget->id}",
            ['expense_id' => $expense->id, 'project_id' => $project->id]
        );

        if ($requiresCoordinatorNotification) {
            $this->notifications->notifyOrgRoles(
                $project,
                ['accountant'],
                'budget_alert',
                'Dépense notable soumise (pour information)',
                "Une dépense de {$expense->amount} sur \"{$budget->category}\" ({$project->name}) dépasse le seuil de {$threshold}. "
                    .'Ceci est une information : elle doit encore être approuvée par le coordinateur avant de vous revenir pour paiement.',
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
                    ."({$budget->getBalance()} FCFA) de cette ligne budgétaire — décision du comptable requise.",
                "/finance?project={$project->id}&budget_line={$budget->id}",
                ['expense_id' => $expense->id, 'project_id' => $project->id]
            );
        }

        // Plan §H — second, higher informational threshold: purely a
        // courtesy heads-up to the org's direction (super_admin), same
        // non-blocking pattern as the accountant's own threshold above.
        // Never a new approval step, never touches ExpensePolicy.
        $directorThreshold = $project->organisation->getExpenseDirectorAlertThreshold();
        if ($directorThreshold !== null && $validated['amount'] >= $directorThreshold) {
            $this->notifications->notifyOrgRoles(
                $project,
                ['super_admin'],
                'budget_alert',
                'Dépense de montant élevé soumise (pour information)',
                "Une dépense de {$expense->amount} sur \"{$budget->category}\" ({$project->name}) dépasse le seuil de {$directorThreshold} FCFA. "
                    .'Ceci est une information : le workflow d\'approbation habituel (coordinateur puis comptable) suit son cours normalement.',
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
     * Step 1 of 2 — coordinator's opportunity approval (ExpensePolicy::approve).
     * Never touches budget_lines.spent (that only happens at validateExpense(),
     * when the accountant actually pays) — this is purely a workflow gate.
     */
    public function approveExpense(Request $request, Project $project, Expense $expense): JsonResponse
    {
        $this->authorizeProject($project);
        if ($expense->budgetLine->project_id !== $project->id) {
            abort(404);
        }
        // A specific message here (instead of falling through to the
        // policy's generic 403) so the coordinator understands *why* —
        // this isn't a permissions gap, the whole point of the 2-step
        // workflow is that the person who asked for the money can't also
        // be the one who says the request is legitimate.
        if ($request->user()->role === 'coordinator' && $expense->submitted_by === $request->user()->id) {
            abort(403, "Vous avez soumis cette dépense vous-même — un autre coordinateur doit valider son opportunité.");
        }
        $this->authorize('approve', $expense);

        $expense->approve($request->user());
        $this->logFinancialAction($expense, 'coordinator_approved', $request->user());

        $this->notifications->notifyOrgRoles(
            $project,
            ['accountant'],
            'budget_alert',
            'Dépense approuvée — en attente de paiement',
            "La dépense de {$expense->amount} sur \"{$expense->budgetLine->category}\" ({$project->name}) a été approuvée par le coordinateur et attend votre validation finale.",
            "/finance?project={$project->id}&budget_line={$expense->budget_line_id}",
            ['expense_id' => $expense->id, 'project_id' => $project->id]
        );

        return response()->json([
            'message' => 'Expense approved — awaiting accountant validation',
            'data' => $expense,
        ]);
    }

    /**
     * Validate an expense (by manager)
     */
    public function validateExpense(Request $request, Project $project, Expense $expense): JsonResponse
    {
        $this->authorizeProject($project);
        if ($expense->budgetLine->project_id !== $project->id) {
            abort(404);
        }
        $this->authorize('validate', $expense);

        $validated = $request->validate([
            'comment' => 'nullable|string',
            // Plan §B.7 — SEUL le comptable fixe/ajuste le taux de change,
            // et seulement ici, au moment de la validation. Requis si la
            // dépense est dans une devise différente de celle du projet et
            // n'a pas déjà de taux.
            'exchange_rate' => 'nullable|numeric|min:0.000001',
        ]);

        if (isset($validated['exchange_rate'])) {
            $expense->update([
                'exchange_rate' => $validated['exchange_rate'],
                'amount_in_reference_currency' => round($expense->amount * $validated['exchange_rate'], 2),
            ]);
        } elseif ($expense->needsExchangeRate()) {
            abort(422, "Cette dépense est en {$expense->currency}, différent de la devise du projet "
                ."({$expense->budgetLine->project->reference_currency}) — indiquez un taux de change (exchange_rate) pour la valider.");
        }

        $expense->validate($request->user());
        $this->logFinancialAction($expense, 'validated', $request->user(), $validated['comment'] ?? null);

        // Update budget spent amount — toujours en devise de référence
        // (amount_in_reference_currency), jamais le montant brut dès qu'une
        // devise étrangère est en jeu. Le fallback sur `amount` ne joue que
        // pour les dépenses sans devise propre créées avant ce champ (ou
        // hors du flux submitExpense, ex. en test) : needsExchangeRate()
        // aurait déjà bloqué plus haut toute dépense réellement en devise
        // étrangère sans taux. Pour le cas par défaut (référence), les deux
        // valeurs sont de toute façon identiques : ce calcul reste
        // strictement inchangé pour tout l'historique existant.
        $budget = $expense->budgetLine;
        $budget->update(['spent' => $budget->spent + ($expense->amount_in_reference_currency ?? $expense->amount)]);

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
        if ($expense->budgetLine->project_id !== $project->id) {
            abort(404);
        }
        if ($request->user()->role === 'coordinator' && $expense->submitted_by === $request->user()->id) {
            abort(403, "Vous avez soumis cette dépense vous-même — un autre coordinateur doit statuer sur son opportunité.");
        }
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

        $role = $request->user()->role;
        // partner (Bailleur) only ever sees paid/validated expenses — never
        // the in-flight approval queue. Forced regardless of any ?status
        // the client sends, not just defaulted, since exposing pending
        // internal workflow state to a funder isn't a filter choice.
        $canSeeAttachmentFiles = in_array($role, ['accountant', 'super_admin', 'partner'], true);
        // Plan §E — file_hash rides along only for the roles that also get
        // the duplicate-attachment check below; partner sees attachment
        // URLs too but has no business seeing internal fraud-control hashes.
        $canSeeDuplicateWarnings = in_array($role, ['accountant', 'super_admin'], true);
        $attachmentColumns = match (true) {
            $canSeeDuplicateWarnings => 'attachments:id,expense_id,file_path,file_hash,type,original_name',
            $canSeeAttachmentFiles => 'attachments:id,expense_id,file_path,type,original_name',
            default => 'attachments:id,expense_id',
        };

        $query = Expense::whereHas('budgetLine', fn ($q) => $q->where('project_id', $project->id))
            // allocated/spent included so the frontend can flag, live, a
            // pending expense that would exceed the line's current balance.
            ->with(['budgetLine:id,category,project_id,allocated,spent', 'submitter:id,name', 'validator:id,name',
                'coordinatorApprover:id,name',
                // Plan §6.1/6.2 — activité associée + pièces jointes (URL
                // complète pour comptable/super_admin/bailleur, id seul sinon).
                'activity:id,name,status', $attachmentColumns]);

        // A field agent only ever sees their own submitted expenses — never
        // the full project ledger a coordinator/se_manager/accountant sees.
        if ($role === 'field_agent') {
            $query->where('submitted_by', $request->user()->id);
        }

        if ($role === 'partner') {
            $query->where('status', 'validated');
        } elseif ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('budget_line_id')) {
            $query->where('budget_line_id', $request->integer('budget_line_id'));
        }

        $expenses = $query->latest()->get();

        if (!$canSeeAttachmentFiles) {
            // ExpenseAttachment::$appends always adds 'url' to the array (as
            // null, once file_path itself isn't selected above) —
            // makeHidden() is needed to drop the key entirely, not just null
            // its value.
            $expenses->each(fn (Expense $e) => $e->attachments->each->makeHidden('url'));
        }

        // Plan §E — un même reçu soumis deux fois comme justificatif (par
        // erreur ou par fraude) est repéré par hash de fichier, jamais
        // bloquant — juste une alerte que le comptable voit avant de payer.
        // Comparé contre TOUTES les pièces jointes du projet, pas seulement
        // celles de la page filtrée actuelle : un doublon reste un doublon
        // même si l'autre dépense a un statut différent.
        if ($canSeeDuplicateWarnings) {
            $hashCounts = \App\Models\ExpenseAttachment::whereHas('expense.budgetLine', fn ($q) => $q->where('project_id', $project->id))
                ->whereNotNull('file_hash')
                ->selectRaw('file_hash, expense_id')
                ->get()
                ->groupBy('file_hash')
                ->filter(fn ($rows) => $rows->pluck('expense_id')->unique()->count() > 1);

            $expenses->each(function (Expense $expense) use ($hashCounts) {
                $duplicateExpenseIds = $expense->attachments
                    ->pluck('file_hash')
                    ->filter()
                    ->flatMap(fn ($hash) => $hashCounts->get($hash, collect())->pluck('expense_id'))
                    ->unique()
                    ->reject(fn ($id) => $id === $expense->id);

                if ($duplicateExpenseIds->isNotEmpty()) {
                    $expense->duplicate_attachment_warning = 'Une pièce jointe de cette dépense a déjà été soumise sur une autre dépense de ce projet — vérifiez qu\'il ne s\'agit pas du même justificatif réutilisé.';
                }
            });
        }

        // CDC: le coordinateur/responsable S&E voit les montants et alertes
        // budgétaires, mais pas le détail des factures (justificatif) — le
        // motif détaillé reste caché une fois la décision prise (validée/
        // rejetée/déjà approuvée) mais DOIT rester visible tant que la
        // dépense est encore 'pending' : c'est justement ce que le
        // coordinateur doit lire pour juger l'opportunité opérationnelle
        // (ExpensePolicy::approve) — le cacher aussi sur ces lignes-là
        // rendrait sa propre étape d'approbation impossible à exercer
        // sérieusement.
        if (in_array($role, ['coordinator', 'se_manager'], true)) {
            $expenses->each(function (Expense $expense) {
                $hidden = $expense->status === 'pending' ? ['proof_url'] : ['proof_url', 'description'];
                $expense->makeHidden($hidden);
            });
        }

        // Plan §D — alertes d'éligibilité bailleur : un signal de contrôle
        // interne pour le comptable/coordinateur, jamais montré au
        // soumetteur (field_agent) ni au bailleur lui-même.
        if (in_array($role, ['field_agent', 'partner'], true)) {
            $expenses->each(fn (Expense $e) => $e->makeHidden('eligibility_warnings'));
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

        // Plan §B.4 — "Fonds engagés" (pending + coordinator_approved, pas
        // encore décaissés — voir BudgetLine::getCommitted()), une seule
        // requête groupée plutôt qu'un N+1 par ligne budgétaire.
        // Plan §B.7 — amount_in_reference_currency si connu ; sinon amount
        // brut si la dépense n'a pas de devise propre (déjà en devise de
        // référence, ou créée avant ce champ) ; NULL (ignoré par SUM) pour
        // une dépense en devise étrangère sans taux confirmé.
        $committedByLine = Expense::whereIn('budget_line_id', $budgets->pluck('id'))
            ->whereIn('status', ['pending', 'coordinator_approved'])
            ->selectRaw('budget_line_id, SUM(COALESCE(amount_in_reference_currency, CASE WHEN currency IS NULL THEN amount END)) as total')
            ->groupBy('budget_line_id')
            ->pluck('total', 'budget_line_id');
        $totalCommitted = (float) $committedByLine->sum();

        $budgetsByCategory = $budgets->groupBy('category')->map(function ($group) use ($committedByLine) {
            $committed = (float) $group->sum(fn ($b) => (float) ($committedByLine[$b->id] ?? 0));

            return [
                'category' => $group->first()->category,
                'allocated' => $group->sum('allocated'),
                'spent' => $group->sum('spent'),
                'committed' => $committed,
                'percentage' => $group->sum('allocated') > 0 ? ($group->sum('spent') / $group->sum('allocated')) * 100 : 0,
            ];
        });

        // Écart budgétaire : % de dépassement du projet dans son ensemble
        // (au-delà de 100% de consommation) — ex. "dépasse son budget de 12%".
        $overrunPercentage = $totalAllocated > 0 && $totalSpent > $totalAllocated
            ? round((($totalSpent - $totalAllocated) / $totalAllocated) * 100, 1)
            : 0;

        // Délai de validation des dépenses : moyenne (heures) entre soumission
        // et traitement (validée ou rejetée), globale et pour les dépenses
        // au-dessus du seuil de validation notable de l'organisation.
        $budgetLineIds = $budgets->pluck('id');
        $processedExpenses = Expense::whereIn('budget_line_id', $budgetLineIds)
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
                // The envelope set at project creation (Project.budget_total)
                // — distinct from total_budget above, which is only the sum
                // of budget LINES actually created so far. A project can
                // have an envelope with zero lines yet (nothing broken down
                // into categories), so the two numbers legitimately differ;
                // the frontend shows both instead of only the line total,
                // which used to make the envelope look like it had vanished.
                'project_budget_envelope' => (float) $project->budget_total,
                'total_spent' => $totalSpent,
                // Plan §B.4 — "Fonds engagés" / "Fonds décaissés" / solde
                // réellement disponible (allocated - spent - committed).
                'total_committed' => $totalCommitted,
                'remaining' => $totalAllocated - $totalSpent,
                'remaining_after_commitments' => $totalAllocated - $totalSpent - $totalCommitted,
                'consumption_percentage' => $totalAllocated > 0 ? ($totalSpent / $totalAllocated) * 100 : 0,
                'overrun_percentage' => $overrunPercentage,
                'avg_validation_delay_hours' => $avgValidationDelayHours,
                'avg_validation_delay_hours_above_threshold' => $avgValidationDelayHoursAboveThreshold,
                'validation_threshold' => $threshold,
            ],
            'by_category' => $budgetsByCategory,
            'alert_count' => $budgets->filter(fn ($b) => $b->shouldTriggerAlert())->count(),
        ]);
    }

    /**
     * GET /api/v1/projects/{project}/finance/indicators
     * Plan §B.5 — indicateurs financiers hybrides S&E, croisant avancement
     * physique et consommation budgétaire. Recalculés à partir des données
     * déjà existantes (BudgetLine, Expense, Activity) — aucune nouvelle
     * table, mêmes formules que celles déjà utilisées en interne par
     * AIService pour la notation de risque, mais enfin exposées comme des
     * métriques nommées et lisibles par un humain.
     */
    public function indicators(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewSummary', BudgetLine::class);

        $budgets = $project->budgetLines()->get();
        $allocated = (float) $budgets->sum('allocated');
        $spent = (float) $budgets->sum('spent');
        $committed = (float) Expense::whereIn('budget_line_id', $budgets->pluck('id'))
            ->whereIn('status', ['pending', 'coordinator_approved'])
            ->selectRaw('SUM(COALESCE(amount_in_reference_currency, CASE WHEN currency IS NULL THEN amount END)) as total')
            ->value('total');

        // TEF — Taux d'Exécution Financière : dépenses réellement décaissées
        // (validées) rapportées au budget total alloué.
        $tefPercent = $allocated > 0 ? round(($spent / $allocated) * 100, 1) : 0.0;

        // TEB — Taux d'Engagement Budgétaire : part du budget déjà engagée
        // OU décaissée (jamais double-comptée : 'pending'/'coordinator_approved'
        // et 'validated' sont par construction mutuellement exclusifs sur une
        // même dépense).
        $tebPercent = $allocated > 0 ? round((($committed + $spent) / $allocated) * 100, 1) : 0.0;

        // Burn rate mensuel + projection d'épuisement, à partir du début du projet.
        $monthsElapsed = $project->start_date
            ? max(1, (int) ceil($project->start_date->diffInDays(now()) / 30))
            : 1;
        $burnRateMonthly = round($spent / $monthsElapsed, 2);
        $remaining = $allocated - $spent;
        $monthsRemaining = $burnRateMonthly > 0 ? round($remaining / $burnRateMonthly, 1) : null;

        // TEP — Taux d'Exécution Physique : activités terminées / total.
        $totalActivities = $project->activities()->count();
        $completedActivities = $project->activities()->where('status', 'completed')->count();
        $tepPercent = $totalActivities > 0 ? round(($completedActivities / $totalActivities) * 100, 1) : 0.0;

        // IPC — Indice de Performance des Coûts : TEP / TEF. ≥1 = le projet
        // avance au moins aussi vite que l'argent se dépense (vert) ;
        // 0.8-1 = vigilance (orange) ; <0.8 = alerte critique (rouge).
        $ipc = $tefPercent > 0 ? round($tepPercent / $tefPercent, 2) : null;
        $ipcStatus = match (true) {
            $ipc === null => 'unknown',
            $ipc >= 1 => 'green',
            $ipc >= 0.8 => 'orange',
            default => 'red',
        };

        return response()->json([
            'data' => [
                'tef_percent' => $tefPercent,
                'teb_percent' => $tebPercent,
                'burn_rate_monthly' => $burnRateMonthly,
                'months_elapsed' => $monthsElapsed,
                'months_remaining_before_exhaustion' => $monthsRemaining,
                'tep_percent' => $tepPercent,
                'completed_activities' => $completedActivities,
                'total_activities' => $totalActivities,
                'ipc' => $ipc,
                'ipc_status' => $ipcStatus,
            ],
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
            ->selectRaw('SUM(COALESCE(amount_in_reference_currency, CASE WHEN currency IS NULL THEN amount END)) as total')
            ->value('total');

        $validatedByMonth = Expense::whereIn('budget_line_id', $budgetLineIds)
            ->where('status', 'validated')
            ->whereNotNull('validated_at')
            ->where('validated_at', '>=', $windowStart)
            ->get()
            ->groupBy(fn ($e) => $e->validated_at->format('Y-m'));

        $months = collect(range(0, 11))->map(fn ($i) => $monthStart->copy()->subMonths(11 - $i)->format('Y-m'));

        $series = $months->map(function ($month) use ($validatedByMonth, &$cumulativeSpent, $totalAllocated) {
            $monthlySpent = round((float) $validatedByMonth->get($month, collect())
                ->sum(fn (Expense $e) => (float) ($e->amount_in_reference_currency ?? ($e->currency === null ? $e->amount : 0))), 2);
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

    /**
     * GET /api/v1/projects/{project}/finance/budgets/{budget}/monthly-burn-rate
     * Plan §F — même principe que monthlySeries() ci-dessus (fenêtre glissante
     * de 12 mois sur les dépenses validées), mais scopé à UNE SEULE ligne
     * budgétaire : le burn-rate global du projet peut sembler sain alors
     * qu'une ligne précise dérape (ex. carburant qui explose en saison des
     * pluies pendant qu'une autre ligne reste sous-consommée). La projection
     * d'épuisement se base sur la moyenne mensuelle observée dans la fenêtre,
     * pas sur tout l'historique du projet — un rythme récent est plus
     * pertinent qu'une moyenne diluée depuis le lancement.
     */
    public function monthlyBurnRate(Project $project, BudgetLine $budget): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($budget->project_id !== $project->id, 404);
        $this->authorize('viewSummary', BudgetLine::class);

        $monthStart = now()->startOfMonth();
        $windowStart = $monthStart->copy()->subMonths(11);

        $validatedByMonth = $budget->expenses()
            ->where('status', 'validated')
            ->whereNotNull('validated_at')
            ->where('validated_at', '>=', $windowStart)
            ->get()
            ->groupBy(fn (Expense $e) => $e->validated_at->format('Y-m'));

        $months = collect(range(0, 11))->map(fn ($i) => $monthStart->copy()->subMonths(11 - $i)->format('Y-m'));

        $monthly = $months->map(fn ($month) => [
            'month' => $month,
            'amount' => round((float) $validatedByMonth->get($month, collect())
                ->sum(fn (Expense $e) => (float) ($e->amount_in_reference_currency ?? ($e->currency === null ? $e->amount : 0))), 2),
        ])->values();

        // Only months that actually have at least one validated expense
        // count toward the average — a line spending nothing for its first
        // 8 months shouldn't have its real burn rate diluted toward zero.
        $activeMonths = $monthly->filter(fn ($m) => $m['amount'] > 0);
        $averageMonthlyBurn = $activeMonths->isNotEmpty() ? round($activeMonths->avg('amount'), 2) : 0.0;

        $balance = $budget->getBalance();
        $projectedMonthsRemaining = $averageMonthlyBurn > 0 ? round($balance / $averageMonthlyBurn, 1) : null;
        $projectedDepletionMonth = $projectedMonthsRemaining !== null
            ? now()->addMonths((int) ceil($projectedMonthsRemaining))->format('Y-m')
            : null;

        return response()->json([
            'data' => [
                'monthly' => $monthly,
                'average_monthly_burn' => $averageMonthlyBurn,
                'balance' => $balance,
                'projected_months_remaining' => $projectedMonthsRemaining,
                'projected_depletion_month' => $projectedDepletionMonth,
            ],
        ]);
    }

    /**
     * POST /v1/projects/{project}/finance/expenses/{expense}/attachments
     * Plan §6.2 — pièces jointes multiples sur une dépense, en complément de
     * l'upload unique historique (proof_file) qui continue de fonctionner.
     * Les fichiers sont validés avec les mêmes types que partout ailleurs
     * dans l'app (ActivityController::storeAttachment). Upload autorisé pour
     * le soumetteur ou un gestionnaire ; listage pour toute personne ayant
     * accès au projet (la confidentialité comptable s'applique comme pour
     * expenses()).
     */
    public function storeAttachments(Request $request, Project $project, Expense $expense): JsonResponse
    {
        $this->authorizeProject($project);
        if ($expense->budgetLine->project_id !== $project->id) {
            abort(404);
        }

        $user = $request->user();
        $isManager = in_array($user->role, ['coordinator', 'se_manager', 'super_admin'], true);
        if ($expense->submitted_by !== $user->id && ! $isManager) {
            abort(403, 'Seul le soumetteur de la dépense ou un gestionnaire du projet peut y ajouter des pièces jointes.');
        }

        $maxKb = (int) (config('security.input_validation.max_file_size', 10 * 1024 * 1024) / 1024);
        $allowedExtensions = implode(',', config('security.input_validation.allowed_file_types', ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'docx']));

        $validated = $request->validate([
            'files' => 'required|array|min:1',
            'files.*' => "file|mimes:{$allowedExtensions}|max:{$maxKb}",
            'type' => 'nullable|in:facture,recu,ordre_mission,autre',
        ]);

        $type = $validated['type'] ?? 'autre';

        // Collection::load() n'existe pas sur une base Collection — on crée
        // d'abord, puis on re-lit via le query builder avec la relation.
        $ids = collect($validated['files'])->map(function ($file) use ($expense, $user, $type) {
            // Plan §E — même mécanisme que FieldSubmission::photo_hashes,
            // calculé avant le store() puisque getRealPath() ne survit pas
            // au déplacement du fichier vers le disque public.
            $hash = hash_file('sha256', $file->getRealPath());

            return ExpenseAttachment::create([
                'expense_id' => $expense->id,
                'file_path' => $file->store('expense-attachments', 'public'),
                'file_hash' => $hash ?: null,
                'type' => $type,
                'original_name' => $file->getClientOriginalName(),
                'uploaded_by' => $user->id,
            ])->id;
        });

        $attachments = ExpenseAttachment::with('uploader:id,name')->whereIn('id', $ids)->get();

        return response()->json([
            'message' => 'Pièce(s) jointe(s) ajoutée(s)',
            'data' => $attachments,
        ], 201);
    }

    /**
     * GET /v1/projects/{project}/finance/reallocations
     * Plan §6.3 — demandes de réallocation budgétaire du projet. Lecture
     * pour les rôles gestionnaires (coordinator/se_manager/super_admin) —
     * le comptable et le bailleur restent sur leurs vues existantes.
     */
    public function reallocationRequests(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $requests = BudgetReallocationRequest::whereIn('from_budget_line_id', $project->budgetLines()->pluck('id'))
            ->with(['fromBudgetLine:id,category', 'toBudgetLine:id,category', 'requester:id,name', 'approver:id,name'])
            ->latest()
            ->get();

        return response()->json(['data' => $requests]);
    }

    /**
     * POST /v1/projects/{project}/finance/reallocations
     * Plan §6.3 — demande de réallocation : transférer une partie de
     * l'enveloppe d'une ligne vers une autre. Additif, ne modifie aucun
     * BudgetLine tant que la demande n'est pas approuvée.
     */
    public function requestReallocation(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', BudgetReallocationRequest::class);

        $validated = $request->validate([
            'from_budget_line_id' => ['required', 'integer', Rule::exists('budget_lines', 'id')->where('project_id', $project->id)],
            'to_budget_line_id' => ['required', 'integer', Rule::exists('budget_lines', 'id')->where('project_id', $project->id)],
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'nullable|string|max:2000',
        ]);

        if ($validated['from_budget_line_id'] === $validated['to_budget_line_id']) {
            abort(422, 'La ligne source et la ligne destination doivent être différentes.');
        }

        $from = BudgetLine::findOrFail($validated['from_budget_line_id']);
        if ($validated['amount'] > $from->getBalance()) {
            abort(422, "Le montant dépasse le solde disponible de la ligne \"{$from->category}\" ({$from->getBalance()} FCFA).");
        }

        $reallocation = BudgetReallocationRequest::create([
            ...$validated,
            'requested_by' => $request->user()->id,
            'status' => 'pending',
        ]);

        return response()->json([
            'message' => 'Demande de réallocation soumise',
            'data' => $reallocation,
        ], 201);
    }

    /**
     * PUT /v1/projects/{project}/finance/reallocations/{reallocation}
     * Plan §6.3 — décision (approbation/rejet) sur une demande pending.
     * À l'approbation : le montant est débité de la ligne source et crédité
     * sur la ligne destination (allocated), puis la demande est clôturée.
     */
    public function decideReallocation(Request $request, Project $project, BudgetReallocationRequest $reallocation): JsonResponse
    {
        $this->authorizeProject($project);
        if (! in_array($reallocation->from_budget_line_id, $project->budgetLines()->pluck('id')->all(), true)) {
            abort(404);
        }
        $this->authorize('decide', $reallocation);

        if ($reallocation->status !== 'pending') {
            abort(422, 'Cette demande a déjà été traitée.');
        }

        $validated = $request->validate([
            'action' => 'required|in:approve,reject',
        ]);

        if ($validated['action'] === 'reject') {
            $reallocation->update([
                'status' => 'rejected',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);

            return response()->json(['message' => 'Demande de réallocation rejetée', 'data' => $reallocation]);
        }

        // Approbation : double écriture atomique sur les deux lignes.
        DB::transaction(function () use ($reallocation, $request) {
            $from = $reallocation->fromBudgetLine;
            $to = $reallocation->toBudgetLine;

            if ($from->allocated < $reallocation->amount) {
                abort(422, 'Le solde de la ligne source est insuffisant au moment de la validation.');
            }

            $from->update(['allocated' => $from->allocated - $reallocation->amount]);
            $to->update(['allocated' => $to->allocated + $reallocation->amount]);

            $reallocation->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Réallocation budgétaire approuvée', 'data' => $reallocation]);
    }
}
