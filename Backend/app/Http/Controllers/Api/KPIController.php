<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Resources\KPIResource;
use App\Jobs\GenerateKpiSuggestionsJob;
use App\Models\KPI;
use App\Models\KPIMeasure;
use App\Models\KpiSuggestion;
use App\Models\Project;
use App\Services\AIService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class KPIController extends \App\Http\Controllers\Controller
{
    use AuthorizesOrganisation;

    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /**
     * Get all KPIs for a project
     */
    public function index(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', KPI::class);

        $query = $project->kpis()->with(['measures.breakdowns', 'budgetLine']);

        // field_agent only ever sees KPIs linked (via a FieldForm) to a
        // submission tied to one of their assigned activities — see KPIPolicy.
        if ($request->user()->role === 'field_agent') {
            $userId = $request->user()->id;
            $query->whereHas(
                'fieldForms.submissions.activity',
                fn ($q) => $q->where(function ($q2) use ($userId) {
                    $q2->where('responsible_id', $userId)
                        ->orWhereHas('assignees', fn ($q3) => $q3->where('users.id', $userId));
                })
            );
        }

        $kpis = $query->get();

        return response()->json([
            'data' => KPIResource::collection($kpis),
        ]);
    }

    /**
     * Create a new KPI
     */
    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', KPI::class);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'type' => 'nullable|in:project,financial,activity',
            'budget_line_id' => ['nullable', Rule::exists('budget_lines', 'id')->where('project_id', $project->id)],
            // Only meaningful for an 'activity' KPI — null tracks every
            // activity in the project, same "null = project-wide aggregate"
            // convention as budget_line_id.
            'goal_id' => ['nullable', Rule::exists('goals', 'id')->where('project_id', $project->id)],
            // Only required for a 'project' KPI — 'financial'/'activity' ones
            // derive target_value/current_value/unit automatically instead (see below).
            'target_value' => 'required_if:type,project|numeric|min:0',
            'baseline' => 'nullable|numeric',
            'unit' => 'required_if:type,project|string|max:50',
            'frequency' => 'required|in:daily,weekly,monthly,quarterly,yearly',
        ]);

        $validated['type'] = $validated['type'] ?? 'project';

        // A financial/activity KPI's target/current/unit are never typed by
        // hand — they're overwritten immediately below by syncFromBudget()/
        // syncFromActivities(), which need the row to already exist (they
        // may log a measure).
        if ($validated['type'] === 'financial') {
            $validated['target_value'] = 0;
            $validated['current_value'] = 0;
            $validated['unit'] = 'FCFA';
        } elseif ($validated['type'] === 'activity') {
            $validated['target_value'] = 0;
            $validated['current_value'] = 0;
            $validated['unit'] = 'activités';
        }

        $kpi = $project->kpis()->create($validated)->refresh();

        if ($kpi->type === 'financial') {
            $kpi->syncFromBudget();
            $kpi->refresh();
        } elseif ($kpi->type === 'activity') {
            $kpi->syncFromActivities();
            $kpi->refresh();
        }

        return response()->json([
            'message' => 'KPI created successfully',
            'data' => new KPIResource($kpi),
        ], 201);
    }

    /**
     * Update a KPI
     */
    public function update(Request $request, Project $project, KPI $kpi): JsonResponse
    {
        $this->authorizeProject($project);
        if ($kpi->project_id !== $project->id) abort(404);
        $this->authorize('update', $kpi);

        $validated = $request->validate([
            'name' => 'string|max:255',
            'description' => 'nullable|string',
            // Re-targeting which budget line a financial KPI tracks (or back
            // to null = whole project) — meaningless for a 'project' KPI.
            'budget_line_id' => ['nullable', Rule::exists('budget_lines', 'id')->where('project_id', $project->id)],
            // Same, for which goal an 'activity' KPI tracks.
            'goal_id' => ['nullable', Rule::exists('goals', 'id')->where('project_id', $project->id)],
            'target_value' => 'numeric|min:0',
            'baseline' => 'nullable|numeric',
            'unit' => 'string|max:50',
            'frequency' => 'in:daily,weekly,monthly,quarterly,yearly',
        ]);

        // A financial/activity KPI's target/current/unit stay derived
        // automatically — never overwritten by hand, even via a general edit
        // (type itself is immutable after creation: not accepted here at all).
        if (in_array($kpi->type, ['financial', 'activity'], true)) {
            unset($validated['target_value'], $validated['unit']);
        }

        $kpi->update($validated);

        if ($kpi->type === 'financial' && $request->has('budget_line_id')) {
            $kpi->syncFromBudget();
        } elseif ($kpi->type === 'activity' && $request->has('goal_id')) {
            $kpi->syncFromActivities();
        }

        return response()->json([
            'message' => 'KPI updated successfully',
            'data' => new KPIResource($kpi),
        ]);
    }

    /**
     * Add a measurement to a KPI
     */
    public function addMeasure(Request $request, Project $project, KPI $kpi): JsonResponse
    {
        $this->authorizeProject($project);
        if ($kpi->project_id !== $project->id) abort(404);
        $this->authorize('addMeasure', $kpi);

        // A financial/activity KPI's value is calculated automatically (from
        // Finance, or from the linked goal's activities) — never entered by hand.
        if ($kpi->type === 'financial') {
            abort(422, "La valeur d'un KPI financier est calculée automatiquement depuis le module Finance — elle ne peut pas être saisie manuellement.");
        }
        if ($kpi->type === 'activity') {
            abort(422, "La valeur d'un KPI d'activités est calculée automatiquement depuis les activités liées — elle ne peut pas être saisie manuellement.");
        }

        $validated = $request->validate([
            'value' => 'required|numeric',
            'collected_at' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        $wasOnTrack = $kpi->isOnTrack();

        $measure = $kpi->measures()->create([
            ...$validated,
            'source' => 'manual',
            'collected_by' => $request->user()->id,
        ]);

        // Cumulative: this measure is an increment, current_value is the sum
        // of every measure ever recorded (see recalculateCurrentValueFromMeasures()).
        $kpi->recalculateCurrentValueFromMeasures();

        // Notify on the transition into "on track" (target reached), not on every subsequent measure
        if (!$wasOnTrack && $kpi->isOnTrack()) {
            $this->notifications->notifyOrgRoles(
                $project,
                ['coordinator', 'se_manager'],
                'kpi_milestone',
                'Objectif KPI atteint',
                "Le KPI \"{$kpi->name}\" du projet \"{$project->name}\" a atteint son objectif ({$kpi->current_value}/{$kpi->target_value} {$kpi->unit}).",
                "/kpis?project={$project->id}&kpi={$kpi->id}",
                ['kpi_id' => $kpi->id, 'project_id' => $project->id]
            );
        }

        return response()->json([
            'message' => 'Measurement added successfully',
            'data' => [
                'measure' => $measure,
                'kpi_performance' => $kpi->calculatePerformance(),
            ],
        ], 201);
    }

    /**
     * POST /v1/projects/{project}/kpis/{kpi}/measures/{measure}/breakdowns
     *
     * §5.3 — désagrégation d'une mesure par dimension (genre, tranche d'âge,
     * région, catégorie...). Purement additif : kpi_measures.value (le total)
     * n'est jamais touché, et une mesure sans ventilation reste valide. La
     * ventilation est RÉÉCRITE en entier (dimension + clé + valeur) : c'est
     * la seule façon pour le frontend de gérer l'édition sans dépendre d'un
     * endpoint par ligne.
     */
    public function addMeasureBreakdowns(Request $request, Project $project, KPI $kpi, KPIMeasure $measure): JsonResponse
    {
        $this->authorizeProject($project);
        if ($kpi->project_id !== $project->id) abort(404);
        if ($measure->kpi_id !== $kpi->id) abort(404);
        $this->authorize('addMeasure', $kpi);

        $validated = $request->validate([
            'breakdowns' => 'required|array',
            'breakdowns.*.dimension' => 'required|string|max:50',
            'breakdowns.*.breakdown_key' => 'required|string|max:100',
            'breakdowns.*.value' => 'required|numeric|min:0',
        ]);

        $measure->breakdowns()->delete();
        foreach ($validated['breakdowns'] as $breakdown) {
            $measure->breakdowns()->create($breakdown);
        }

        return response()->json([
            'message' => 'Désagrégation enregistrée avec succès',
            'data' => $measure->breakdowns()->orderBy('dimension')->get(),
        ], 200);
    }

    /**
     * Get KPI measurement history
     */    public function history(Project $project, KPI $kpi, Request $request): JsonResponse
    {
        $this->authorizeProject($project);
        if ($kpi->project_id !== $project->id) abort(404);
        $this->authorize('view', $kpi);

        $query = $kpi->measures();

        // Date range filter
        if ($request->has('from') && $request->has('to')) {
            $query->whereBetween('collected_at', [
                $request->from,
                $request->to,
            ]);
        }

        $measures = $query->with('breakdowns')->orderBy('collected_at', 'desc')->paginate(50);

        return response()->json([
            'data' => $measures,
            'meta' => [
                'total' => $measures->total(),
                'per_page' => $measures->perPage(),
            ],
        ]);
    }

    /**
     * Get KPI performance analysis
     */
    public function performance(Project $project, KPI $kpi): JsonResponse
    {
        $this->authorizeProject($project);
        if ($kpi->project_id !== $project->id) abort(404);
        $this->authorize('view', $kpi);

        $measures = $kpi->measures()->orderBy('collected_at')->get();
        $performance = $kpi->calculatePerformance();
        $isOnTrack = $kpi->isOnTrack();

        return response()->json([
            'kpi' => new KPIResource($kpi),
            'analysis' => [
                'performance_percentage' => $performance,
                'is_on_track' => $isOnTrack,
                'status' => $isOnTrack ? 'ON TRACK' : 'AT RISK',
                'measures_count' => $measures->count(),
                'trend' => $this->calculateTrend($measures),
            ],
        ]);
    }

    /**
     * Calculate trend (improving, stable, declining)
     */
    private function calculateTrend($measures): string
    {
        if ($measures->count() < 2) return 'insufficient_data';

        $recent = $measures->slice(-5)->pluck('value')->toArray();
        if (count($recent) < 2) return 'insufficient_data';

        $avg_recent = array_sum(array_slice($recent, -3)) / min(3, count($recent));
        $avg_previous = array_sum(array_slice($recent, 0, -3)) / max(1, count($recent) - 3);

        if ($avg_recent > $avg_previous * 1.05) return 'improving';
        if ($avg_recent < $avg_previous * 0.95) return 'declining';
        return 'stable';
    }

    /**
     * GET /v1/projects/{project}/kpis/suggestions — read-only list of
     * pending AI suggestions, safe on every page load (never regenerates).
     */
    public function suggestions(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', KPI::class);

        return response()->json([
            'data' => KpiSuggestion::where('project_id', $project->id)->where('status', 'pending')->get(),
        ]);
    }

    /**
     * POST /v1/projects/{project}/kpis/generate-suggestions — also the
     * "Régénérer" button. Clears previous *pending* suggestions first;
     * accepted/rejected/modified ones are left alone as history.
     */
    public function generateSuggestions(Project $project, AIService $aiService): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', KPI::class);

        KpiSuggestion::where('project_id', $project->id)->where('status', 'pending')->delete();

        try {
            (new GenerateKpiSuggestionsJob($project->id))->handle($aiService);
        } catch (\App\Exceptions\ProjectTypeRequiredException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json([
            'data' => KpiSuggestion::where('project_id', $project->id)->where('status', 'pending')->get(),
        ]);
    }

    /**
     * POST /v1/kpi-suggestions/{suggestion}/accept — creates the real KPI
     * ('project' type: manually/field-collection measured). Overriding any
     * field marks the suggestion 'modified' instead of 'accepted'.
     */
    public function acceptSuggestion(Request $request, KpiSuggestion $suggestion): JsonResponse
    {
        $this->authorizeProject($suggestion->project);
        $this->authorize('create', KPI::class);

        if ($suggestion->status !== 'pending') {
            abort(422, 'Cette suggestion a déjà été traitée.');
        }

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'unit' => 'nullable|string|max:50',
            'target_value' => 'nullable|numeric|min:0',
            'frequency' => 'nullable|in:daily,weekly,monthly,quarterly,yearly',
        ]);

        $final = [
            'name' => $validated['name'] ?? $suggestion->name,
            'unit' => $validated['unit'] ?? $suggestion->unit,
            'target_value' => $validated['target_value'] ?? $suggestion->target_value,
            'frequency' => $validated['frequency'] ?? 'monthly',
        ];
        $wasModified = $final['name'] !== $suggestion->name
            || $final['unit'] !== $suggestion->unit
            || (float) $final['target_value'] !== (float) $suggestion->target_value;

        $kpi = $suggestion->project->kpis()->create([
            ...$final,
            'type' => 'project',
            'description' => $suggestion->justification,
        ])->refresh();

        $suggestion->update(['status' => $wasModified ? 'modified' : 'accepted']);

        return response()->json([
            'message' => 'KPI créé à partir de la suggestion IA',
            'data' => new KPIResource($kpi),
        ], 201);
    }

    /**
     * POST /v1/kpi-suggestions/{suggestion}/reject — nothing created.
     */
    public function rejectSuggestion(KpiSuggestion $suggestion): JsonResponse
    {
        $this->authorizeProject($suggestion->project);
        $this->authorize('create', KPI::class);

        if ($suggestion->status !== 'pending') {
            abort(422, 'Cette suggestion a déjà été traitée.');
        }

        $suggestion->update(['status' => 'rejected']);

        return response()->json(['message' => 'Suggestion rejetée']);
    }

    /**
     * A2 — GET /v1/projects/{project}/kpi-extraction-suggestions
     * Suggestions en attente issues du texte libre (commentaires), distinctes
     * des KpiSuggestion ci-dessus (celles-là proposent de NOUVEAUX KPI selon
     * le type de projet ; celles-ci proposent une VALEUR pour un KPI déjà
     * existant, extraite d'un commentaire — voir ExtractKpiFromCommentJob).
     */
    public function extractionSuggestions(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', KPI::class);

        return response()->json([
            'data' => \App\Models\KpiExtractionSuggestion::where('project_id', $project->id)
                ->where('status', 'pending')
                ->with('kpi:id,name,unit')
                ->latest()
                ->get(),
        ]);
    }

    /**
     * POST /v1/kpi-extraction-suggestions/{suggestion}/accept — crée une
     * vraie KPIMeasure (source='ai_extraction', collected_by=null : marque
     * son origine IA, même convention que le null identified_by d'un risque
     * auto-détecté). La valeur peut être corrigée à l'acceptation.
     */
    public function acceptExtractionSuggestion(Request $request, \App\Models\KpiExtractionSuggestion $suggestion): JsonResponse
    {
        $this->authorizeProject($suggestion->project);
        $kpi = $suggestion->kpi;
        $this->authorize('addMeasure', $kpi);

        if ($suggestion->status !== 'pending') {
            abort(422, 'Cette suggestion a déjà été traitée.');
        }

        $validated = $request->validate([
            'value' => 'nullable|numeric',
        ]);
        $finalValue = $validated['value'] ?? $suggestion->suggested_value;

        $wasOnTrack = $kpi->isOnTrack();

        $measure = $kpi->measures()->create([
            'value' => $finalValue,
            'source' => 'ai_extraction',
            'collected_at' => now(),
            'collected_by' => null,
            'notes' => "Extrait automatiquement : \"{$suggestion->excerpt}\"",
        ]);

        $kpi->recalculateCurrentValueFromMeasures();
        $suggestion->update(['status' => 'accepted']);

        if (!$wasOnTrack && $kpi->isOnTrack()) {
            $this->notifications->notifyOrgRoles(
                $suggestion->project,
                ['coordinator', 'se_manager'],
                'kpi_milestone',
                'Objectif KPI atteint',
                "Le KPI \"{$kpi->name}\" du projet \"{$suggestion->project->name}\" a atteint son objectif ({$kpi->current_value}/{$kpi->target_value} {$kpi->unit}).",
                "/kpis?project={$suggestion->project_id}&kpi={$kpi->id}",
                ['kpi_id' => $kpi->id, 'project_id' => $suggestion->project_id]
            );
        }

        return response()->json([
            'message' => 'Mesure enregistrée à partir de la suggestion IA',
            'data' => ['measure' => $measure, 'kpi_performance' => $kpi->calculatePerformance()],
        ], 201);
    }

    /**
     * POST /v1/kpi-extraction-suggestions/{suggestion}/reject — rien créé.
     */
    public function rejectExtractionSuggestion(\App\Models\KpiExtractionSuggestion $suggestion): JsonResponse
    {
        $this->authorizeProject($suggestion->project);
        $this->authorize('addMeasure', $suggestion->kpi);

        if ($suggestion->status !== 'pending') {
            abort(422, 'Cette suggestion a déjà été traitée.');
        }

        $suggestion->update(['status' => 'rejected']);

        return response()->json(['message' => 'Suggestion rejetée']);
    }

    /**
     * Delete a KPI
     */
    public function destroy(Project $project, KPI $kpi): JsonResponse
    {
        $this->authorizeProject($project);
        if ($kpi->project_id !== $project->id) abort(404);
        $this->authorize('delete', $kpi);

        $kpi->delete();

        return response()->json(['message' => 'KPI deleted successfully']);
    }

}
