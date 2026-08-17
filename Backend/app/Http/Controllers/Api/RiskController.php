<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Resources\RiskResource;
use App\Jobs\GenerateRiskMitigationPlanJob;
use App\Jobs\GenerateRiskMitigationRecommendationJob;
use App\Jobs\GenerateRiskSuggestionsJob;
use App\Models\AIRecommendation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\RiskScoreHistory;
use App\Models\RiskSuggestion;
use App\Services\AIService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group ⚠️ Risques
 *
 * CRUD des risques projet. Le score (probabilité × impact) et le niveau
 * sont calculés automatiquement par le modèle Risk.
 */
class RiskController extends \App\Http\Controllers\Controller
{
    use AuthorizesOrganisation;

    public function __construct(
        private readonly NotificationService $notifications,
    ) {
    }

    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', [Risk::class, $project]);

        return response()->json([
            'data' => RiskResource::collection($project->risks()->with('owner:id,name')->latest()->get()),
        ]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', [Risk::class, $project]);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'category' => ['required', Rule::in(Risk::CATEGORIES)],
            'probability' => 'required|integer|min:1|max:5',
            'impact' => 'required|integer|min:1|max:5',
            'status' => [Rule::in(['identified', 'monitoring', 'mitigated', 'occurred', 'closed'])],
            'owner_id' => 'nullable|exists:users,id',
            'identified_at' => 'nullable|date',
        ]);

        $risk = $project->risks()->create([
            ...$validated,
            'identified_by' => $request->user()->id,
            'identified_at' => $validated['identified_at'] ?? now(),
        ])->refresh();

        // Never left blank for a human to compose — a plan of action is
        // proposed automatically the moment the risk exists (can still be
        // refined by hand afterwards via update()). Dispatched rather than
        // called inline: the real LLM call can take several seconds, and
        // blocking the response on it meant a client that timed out and
        // retried could silently create a duplicate Risk. refresh() picks up
        // the result when the queue is 'sync' (tests, and this job finishes
        // before the response is built); on a real queue it's a no-op here —
        // mitigation is still null in the response, filled in moments later.
        GenerateRiskMitigationPlanJob::dispatch($risk->id);
        // Module 3 — un risque déclaré d'emblée orange/rouge doit produire sa
        // carte de recommandation immédiatement, sans attendre une
        // réévaluation ultérieure.
        $this->dispatchMitigationRecommendation($risk);
        $risk->refresh()->load('owner:id,name');

        if ($risk->getRiskLevel() === 'CRITICAL') {
            $this->notifications->notifyOrgRoles(
                $project,
                ['coordinator', 'se_manager'],
                'risk_alert',
                'Risque critique déclaré',
                "Un risque critique a été déclaré sur \"{$project->name}\" : {$risk->description}",
                "/risks?project={$project->id}&risk={$risk->id}",
                ['risk_id' => $risk->id, 'project_id' => $project->id]
            );
        }

        return response()->json([
            'message' => 'Risque déclaré avec succès',
            'data' => new RiskResource($risk),
        ], 201);
    }

    public function show(Risk $risk): JsonResponse
    {
        $this->authorizeProject($risk->project);
        $this->authorize('view', $risk);

        $risk->load(['histories.changedBy:id,name', 'owner:id,name']);

        return response()->json([
            'data' => new RiskResource($risk),
        ]);
    }

    public function update(Request $request, Risk $risk): JsonResponse
    {
        $this->authorizeProject($risk->project);
        $this->authorize('update', $risk);

        $validated = $request->validate([
            'title' => 'string|max:255',
            'description' => 'string',
            'category' => [Rule::in(Risk::CATEGORIES)],
            'probability' => 'integer|min:1|max:5',
            'impact' => 'integer|min:1|max:5',
            'mitigation' => 'nullable|string',
            'status' => [Rule::in(['identified', 'monitoring', 'mitigated', 'occurred', 'closed'])],
            'owner_id' => 'nullable|exists:users,id',
            'status_change_note' => 'nullable|string',
            // A7/B5 — jamais requis côté serveur (voir la migration), mais
            // encouragé côté formulaire lors d'une clôture/mitigation.
            'resolution_note' => 'nullable|string',
        ]);

        // Transient — read by Risk's updated() hook to log RiskHistory, never itself persisted.
        $risk->statusChangeNote = $validated['status_change_note'] ?? null;
        unset($validated['status_change_note']);

        $wasCritical = $risk->getRiskLevel() === 'CRITICAL';
        $wasSevere = $risk->score >= Risk::HIGH_THRESHOLD;
        $risk->update($validated);

        // Module 3 — la carte de recommandation apparaît au PASSAGE à
        // l'orange/rouge, pas à chaque enregistrement d'un risque déjà grave
        // (le coordinateur qui corrige une faute de frappe sur un risque
        // critique ne doit pas se voir renotifier).
        if (!$wasSevere) {
            $this->dispatchMitigationRecommendation($risk);
        }

        // Symétrique : la condition qui a fait naître la carte n'existe plus
        // (risque redescendu sous le seuil, atténué ou clôturé) — on la lève
        // au lieu de la laisser traîner en attente d'une décision devenue
        // sans objet, exactement comme AIRecommendation::resolveFor() le fait
        // déjà pour les recommandations du scan nocturne.
        if ($risk->score < Risk::HIGH_THRESHOLD || in_array($risk->status, ['mitigated', 'closed'], true)) {
            AIRecommendation::resolveFor($risk->project, GenerateRiskMitigationRecommendationJob::SOURCE_TYPE, $risk->id);
        }

        if (!$wasCritical && $risk->getRiskLevel() === 'CRITICAL') {
            $this->notifications->notifyOrgRoles(
                $risk->project,
                ['coordinator', 'se_manager'],
                'risk_alert',
                'Risque devenu critique',
                "Le risque \"{$risk->description}\" sur \"{$risk->project->name}\" est désormais classé critique.",
                "/risks?project={$risk->project_id}&risk={$risk->id}",
                ['risk_id' => $risk->id, 'project_id' => $risk->project_id]
            );
        }

        return response()->json([
            'message' => 'Risque mis à jour',
            'data' => new RiskResource($risk->load('owner:id,name')),
        ]);
    }

    /**
     * GET /v1/projects/{project}/risks/summary — aggregate-only replacement
     * for partner's now-blocked direct read access (Priority 0): a count,
     * never individual risk detail (no title/description/mitigation).
     *
     * Distinct from Project::risk_score (the AIService composite 0-100
     * score blending activities/budget/KPI/risks, shown on dashboards) —
     * this summary is a plain count of declared risks in this module. The
     * two intentionally coexist rather than merging into one number.
     */
    public function summary(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewSummary', [Risk::class, $project]);

        return response()->json([
            'data' => [
                'active_risks_count' => $project->risks()->where('status', '!=', 'closed')->count(),
                'critical_or_high_count' => $project->risks()
                    ->where('status', '!=', 'closed')
                    ->where('score', '>=', Risk::HIGH_THRESHOLD)
                    ->count(),
            ],
        ]);
    }

    /**
     * GET /v1/projects/{project}/risks/score-history — B2 : courbe de
     * tendance du risque. RiskScoreHistory est déjà alimentée chaque nuit
     * par le cron predictions:scan (Project::recordRiskScore()) — cet
     * endpoint ne fait qu'exposer une série déjà stockée, aucun nouveau calcul.
     */
    public function scoreHistory(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', [Risk::class, $project]);

        return response()->json([
            'data' => RiskScoreHistory::where('project_id', $project->id)
                ->orderBy('created_at')
                ->limit(180)
                ->get(['risk_score', 'risk_level', 'factors', 'created_at']),
        ]);
    }

    public function destroy(Risk $risk): JsonResponse
    {
        $this->authorizeProject($risk->project);
        $this->authorize('delete', $risk);

        $risk->delete();

        return response()->json(['message' => 'Risque supprimé']);
    }

    /**
     * GET /v1/projects/{project}/risks/suggestions — read-only list of
     * pending AI suggestions, safe on every page load (never regenerates).
     */
    public function suggestions(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', [Risk::class, $project]);

        return response()->json([
            'data' => RiskSuggestion::where('project_id', $project->id)->where('status', 'pending')->get(),
        ]);
    }

    /**
     * POST /v1/projects/{project}/risks/generate-suggestions — also the
     * "Régénérer" button. Clears previous *pending* suggestions first;
     * accepted/rejected/modified ones are left alone as history.
     */
    public function generateSuggestions(Project $project, AIService $aiService): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', [Risk::class, $project]);

        RiskSuggestion::where('project_id', $project->id)->where('status', 'pending')->delete();

        try {
            (new GenerateRiskSuggestionsJob($project->id))->handle($aiService);
        } catch (\App\Exceptions\ProjectTypeRequiredException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'data' => RiskSuggestion::where('project_id', $project->id)->where('status', 'pending')->get(),
        ]);
    }

    /**
     * POST /v1/risk-suggestions/{suggestion}/accept — creates the real Risk.
     * identified_by is left null: that's what marks this Risk as
     * AI-originated rather than manually declared (RiskController::store()
     * always sets identified_by to the declaring user). Overriding any field
     * marks the suggestion 'modified' instead of 'accepted'.
     */
    public function acceptSuggestion(Request $request, RiskSuggestion $suggestion): JsonResponse
    {
        $this->authorizeProject($suggestion->project);
        $this->authorize('create', [Risk::class, $suggestion->project]);

        if ($suggestion->status !== 'pending') {
            abort(422, 'Cette suggestion a déjà été traitée.');
        }

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'category' => ['nullable', Rule::in(Risk::CATEGORIES)],
            'probability' => 'nullable|integer|min:1|max:5',
            'impact' => 'nullable|integer|min:1|max:5',
        ]);

        $final = [
            'title' => $validated['title'] ?? $suggestion->title,
            'category' => $validated['category'] ?? $suggestion->category,
            'probability' => $validated['probability'] ?? $suggestion->probability,
            'impact' => $validated['impact'] ?? $suggestion->impact,
        ];
        $wasModified = $final['title'] !== $suggestion->title
            || $final['category'] !== $suggestion->category
            || $final['probability'] !== $suggestion->probability
            || $final['impact'] !== $suggestion->impact;

        $risk = $suggestion->project->risks()->create([
            ...$final,
            'description' => $suggestion->justification,
            'identified_by' => null,
            'identified_at' => now(),
        ])->refresh();

        GenerateRiskMitigationPlanJob::dispatch($risk->id);
        $this->dispatchMitigationRecommendation($risk);
        $risk->refresh();

        $suggestion->update(['status' => $wasModified ? 'modified' : 'accepted']);

        return response()->json([
            'message' => 'Risque créé à partir de la suggestion IA',
            'data' => new RiskResource($risk),
        ], 201);
    }

    /**
     * Module 3 — un risque orange (HIGH) ou rouge (CRITICAL) déclenche la
     * consultation de la base de connaissances historique. En dessous du
     * seuil, rien : un risque faible n'a pas besoin qu'on mobilise
     * l'expérience passée de toute l'organisation.
     */
    private function dispatchMitigationRecommendation(Risk $risk): void
    {
        if ($risk->score >= Risk::HIGH_THRESHOLD) {
            GenerateRiskMitigationRecommendationJob::dispatch($risk->id);
        }
    }

    /**
     * GET /v1/projects/{project}/risks/mitigation-recommendations — les
     * cartes en attente de décision du coordinateur, une par risque.
     * Endpoint dédié plutôt qu'un champ de plus sur RiskResource : la liste
     * des risques est chargée à chaque affichage de la page, alors que ces
     * cartes sont rares, et les rattacher à la ressource imposerait une
     * requête par risque (N+1) pour un encart le plus souvent vide.
     */
    public function mitigationRecommendations(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', [Risk::class, $project]);

        $recommendations = AIRecommendation::where('project_id', $project->id)
            ->where('source_type', GenerateRiskMitigationRecommendationJob::SOURCE_TYPE)
            ->whereNull('read_at')
            ->orderByDesc('generated_at')
            ->get()
            ->map(fn (AIRecommendation $recommendation) => [
                'id' => $recommendation->id,
                'confidence' => $recommendation->confidence,
                'generated_at' => $recommendation->generated_at,
                ...(json_decode($recommendation->content, true) ?? []),
            ]);

        return response()->json(['data' => $recommendations]);
    }

    /**
     * POST /v1/risks/{risk}/apply-recommendation — « Souhaitez-vous
     * appliquer cette mesure ? », réponse oui : la mesure éprouvée devient
     * le plan de mitigation du risque et la carte disparaît.
     *
     * Le plan précédent n'est pas silencieusement écrasé — il est conservé
     * en préambule dans le champ mitigation. Le plan généré à la création
     * peut contenir des éléments propres à ce risque-ci que la mesure
     * historique ne couvre pas ; les perdre sur un clic serait une perte de
     * données que rien ne permettrait de rattraper.
     */
    public function applyRecommendation(Risk $risk): JsonResponse
    {
        $this->authorizeProject($risk->project);
        $this->authorize('update', $risk);

        $recommendation = AIRecommendation::where('project_id', $risk->project_id)
            ->where('source_type', GenerateRiskMitigationRecommendationJob::SOURCE_TYPE)
            ->where('source_id', $risk->id)
            ->whereNull('read_at')
            ->latest('generated_at')
            ->first();

        if (!$recommendation) {
            abort(404, 'Aucune recommandation en attente pour ce risque.');
        }

        $content = json_decode($recommendation->content, true) ?? [];
        $action = trim((string) ($content['recommended_action'] ?? ''));

        if ($action === '') {
            abort(422, 'Cette recommandation ne contient aucune mesure applicable.');
        }

        $previous = trim((string) $risk->mitigation);
        $applied = "Mesure éprouvée appliquée : {$action}";

        $risk->update([
            'mitigation' => $previous === '' ? $applied : "{$applied}\n\nPlan précédent : {$previous}",
        ]);

        $recommendation->markAsRead();

        return response()->json([
            'message' => 'Mesure appliquée au plan de mitigation',
            'data' => new RiskResource($risk->load('owner:id,name')),
        ]);
    }

    /**
     * POST /v1/risks/{risk}/dismiss-recommendation — réponse non. La carte
     * est marquée lue (donc retirée de l'écran) sans rien modifier sur le
     * risque. Distinct de applyRecommendation() côté journal : la
     * recommandation reste consultable en base, seul son statut « en attente
     * de décision » disparaît.
     */
    public function dismissRecommendation(Risk $risk): JsonResponse
    {
        $this->authorizeProject($risk->project);
        $this->authorize('update', $risk);

        AIRecommendation::resolveFor($risk->project, GenerateRiskMitigationRecommendationJob::SOURCE_TYPE, $risk->id);

        return response()->json(['message' => 'Recommandation écartée']);
    }

    /**
     * POST /v1/risk-suggestions/{suggestion}/reject — nothing created.
     */
    public function rejectSuggestion(RiskSuggestion $suggestion): JsonResponse
    {
        $this->authorizeProject($suggestion->project);
        $this->authorize('create', [Risk::class, $suggestion->project]);

        if ($suggestion->status !== 'pending') {
            abort(422, 'Cette suggestion a déjà été traitée.');
        }

        $suggestion->update(['status' => 'rejected']);

        return response()->json(['message' => 'Suggestion rejetée']);
    }
}
