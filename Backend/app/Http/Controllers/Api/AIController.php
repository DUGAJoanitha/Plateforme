<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\AIConversation;
use App\Models\AIRecommendation;
use App\Models\BudgetLine;
use App\Models\KPI;
use App\Models\Project;
use App\Models\Risk;
use App\Services\AIService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AIController extends Controller
{
    use AuthorizesOrganisation;

    public function __construct(protected AIService $aiService) {}

    /**
     * GET /api/v1/ai/status
     * Statut du moteur IA pour la page Paramètres : quel provider est
     * réellement configuré (Gemini/OpenAI), ou si l'app tourne en mode mock
     * faute de clé API.
     */
    public function status(): JsonResponse
    {
        return response()->json(['data' => $this->aiService->status()]);
    }

    /**
     * POST /api/v1/projects/{project}/ai/analyze
     * Lance une analyse complète du projet par l'IA.
     */
    public function analyze(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $result = $this->aiService->analyzeProject($project);

        // Persister les recommandations en base — même dédup que
        // ScanProjectPredictions (AIRecommendation::upsertFor()) : relancer
        // une analyse manuelle met à jour une recommandation non lue déjà
        // émise pour ce même type plutôt que d'en empiler une nouvelle.
        foreach ($result['recommendations'] ?? [] as $rec) {
            AIRecommendation::upsertFor(
                $project,
                $rec['type'],
                'manual_analysis',
                null,
                $rec['title'],
                $rec['description'],
                $rec['priority'],
                $rec['priority'] === 'CRITICAL' ? 0.9 : 0.7
            );
        }

        return response()->json([
            'data'    => $result,
            'message' => 'Project analysis completed',
        ]);
    }

    /**
     * POST /api/v1/projects/{project}/ai/predict-risks
     * Prédit les risques du projet.
     */
    public function predictRisks(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $result = $this->aiService->predictRisks($project);

        // Mettre à jour le risk_score du projet + historiser (RiskScoreHistory)
        $project->recordRiskScore($result['risk_score'], $result['risk_level'], $result['risk_factors']);

        return response()->json(['data' => $result]);
    }

    /**
     * POST /api/v1/projects/{project}/ai/budget-forecast
     * Prévision budgétaire sur N mois.
     */
    public function budgetForecast(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate([
            'horizon_months' => 'nullable|integer|min:1|max:24',
        ]);

        $result = $this->aiService->forecastBudget($project, $validated['horizon_months'] ?? 3);

        return response()->json(['data' => $result]);
    }

    /**
     * GET /api/v1/projects/{project}/ai/budget-forecast/accuracy
     * Compare les prévisions budgétaires passées (BudgetForecast) à la
     * dépense réelle actuelle, pour mesurer la fiabilité du module de
     * prévision dans le temps plutôt que de ne jamais la vérifier.
     */
    public function budgetForecastAccuracy(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        return response()->json(['data' => $this->aiService->backtestBudgetForecasts($project)]);
    }

    /**
     * GET /api/v1/projects/{project}/ai/recommendations
     * Récupère les recommandations IA enregistrées pour un projet.
     */
    public function recommendations(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $recommendations = AIRecommendation::where('project_id', $project->id)
            ->orderByDesc('generated_at')
            ->paginate(10);

        return response()->json(['data' => $recommendations]);
    }

    /**
     * DELETE /api/v1/ai/recommendations/{recommendation}
     * Marque une recommandation comme lue.
     */
    public function markRead(AIRecommendation $recommendation): JsonResponse
    {
        $recommendation->markAsRead();

        return response()->json(['message' => 'Recommendation marked as read']);
    }

    /**
     * POST /api/v1/ai/chat
     * Assistant IA conversationnel. Ce endpoint ne persiste rien côté
     * serveur (pas de conversation_id) — c'est le frontend qui renvoie, à
     * chaque appel, les derniers messages affichés à l'écran dans `history`
     * pour que le modèle en garde le fil. Sans ce champ (ancien
     * comportement), chaque message était traité isolément.
     */
    public function chat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message'    => 'required|string|max:2000',
            'project_id' => 'nullable|exists:projects,id',
            'history'    => 'nullable|array|max:20',
            'history.*.role' => 'required_with:history|in:user,assistant',
            'history.*.content' => 'required_with:history|string|max:2000',
        ]);

        $project = isset($validated['project_id'])
            ? Project::find($validated['project_id'])
            : null;

        if ($project) {
            $this->authorizeProject($project);
        }

        $result = $this->aiService->chat($validated['message'], $request->user(), $project, $validated['history'] ?? []);

        return response()->json(['data' => $result]);
    }

    /**
     * POST /api/v1/ai/analyze
     * Point d'entrée unique du widget IA contextuel (bouton ✨ "Analyser avec l'IA").
     * Assemble les données pertinentes selon context_type, appelle l'IA, et persiste
     * l'échange dans AIConversation (une conversation par utilisateur+contexte).
     */
    public function contextualAnalyze(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'context_type'  => ['required', Rule::in(['project', 'budget', 'kpi', 'activity', 'risk', 'dashboard', 'onboarding'])],
            'context_id'    => 'nullable|integer',
            'user_question' => 'nullable|string|max:2000',
        ]);

        $user = $request->user();
        $contextType = $validated['context_type'];
        $contextId = $validated['context_id'] ?? null;
        $question = $validated['user_question'] ?? null;

        $context = match ($contextType) {
            'project' => ['project' => $this->resolveProject($contextId)],
            'budget'  => ['budgetLine' => $this->resolveBudgetLine($contextId)],
            'kpi'     => ['kpi' => $this->resolveKpi($contextId)],
            'activity' => ['activity' => $this->resolveActivity($contextId)],
            'risk'    => ['risk' => $this->resolveRisk($contextId)],
            'dashboard' => ['stats' => $this->buildDashboardStats($user)],
            'onboarding' => ['sector' => $user->organisation?->sector],
            default => [],
        };

        // Fetched BEFORE calling the AI so its existing messages can be replayed
        // as conversation history — this used to be persisted and shown to the
        // user as a continuous thread, but never actually sent back to the
        // model, so every follow-up question was answered with no memory of
        // what was just discussed.
        $conversation = AIConversation::firstOrNew([
            'user_id' => $user->id,
            'context_type' => $contextType,
            'context_id' => $contextId,
        ]);
        if (!$conversation->exists) {
            $conversation->messages = [];
        }

        $result = $this->aiService->contextualAnalyze($contextType, $context, $question, $conversation->messages ?? []);

        $conversation->appendExchange($question, $result['response']);

        return response()->json([
            'data' => [
                'response'        => $result['response'],
                'mode'            => $result['mode'],
                'conversation_id' => $conversation->id,
                'messages'        => $conversation->messages,
            ],
        ]);
    }

    private function resolveProject(?int $id): Project
    {
        abort_if(!$id, 422, 'context_id requis pour context_type=project');
        $project = Project::findOrFail($id);
        $this->authorizeProject($project);

        return $project;
    }

    private function resolveBudgetLine(?int $id): BudgetLine
    {
        abort_if(!$id, 422, 'context_id requis pour context_type=budget');
        $budgetLine = BudgetLine::with('project')->findOrFail($id);
        $this->authorizeProject($budgetLine->project);

        return $budgetLine;
    }

    private function resolveKpi(?int $id): KPI
    {
        abort_if(!$id, 422, 'context_id requis pour context_type=kpi');
        $kpi = KPI::with('project')->findOrFail($id);
        $this->authorizeProject($kpi->project);

        return $kpi;
    }

    private function resolveActivity(?int $id): Activity
    {
        abort_if(!$id, 422, 'context_id requis pour context_type=activity');
        $activity = Activity::with('project')->findOrFail($id);
        $this->authorizeProject($activity->project);

        return $activity;
    }

    /**
     * The Risk module (unlike KPI/budget/activity) has no broad readership —
     * accountant/field_agent/partner are blocked from raw risk detail
     * everywhere else (RiskPolicy), so this endpoint must enforce the same
     * Policy, not just org-scoping, or it would reopen exactly the access
     * the Priority 0 correction closed.
     */
    private function resolveRisk(?int $id): Risk
    {
        abort_if(!$id, 422, 'context_id requis pour context_type=risk');
        $risk = Risk::with('project')->findOrFail($id);
        $this->authorizeProject($risk->project);
        $this->authorize('view', $risk);

        return $risk;
    }

    private function buildDashboardStats($user): array
    {
        $query = Project::query();
        if ($user->role !== 'super_admin') {
            $query->where('org_id', $user->org_id);
        }

        $projects = $query->get();

        return [
            'total_projects'    => $projects->count(),
            'at_risk_projects'  => $projects->where('risk_score', '>=', 50)->count(),
            'active_projects'   => $projects->where('status', 'active')->count(),
            'completed_projects' => $projects->where('status', 'completed')->count(),
        ];
    }
}
