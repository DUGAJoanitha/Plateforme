<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Resources\ProjectResource;
use App\Jobs\GenerateBudgetSuggestionsJob;
use App\Jobs\GenerateRiskSuggestionsJob;
use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * @group 📁 Projets
 *
 * Gestion des projets, dashboard, et duplication. Tous les endpoints nécessitent une authentification.
 */
class ProjectController extends \App\Http\Controllers\Controller
{
    use AuthorizesOrganisation;

    /**
     * GET /v1/project-types — the type-selection cards shown before project
     * creation, and the catalogue backing the "+" extra-fields picker. Kept
     * lightweight: kpi_templates/risk_categories stay server-side only (used
     * by AIService), never sent to the frontend.
     */
    public function types(): JsonResponse
    {
        return response()->json([
            'data' => collect(config('project_types.options'))->map(fn ($preset, $key) => [
                'key' => $key,
                'label' => $preset['label'],
                'description' => $preset['description'],
                'extra_fields' => $preset['extra_fields'],
            ])->values(),
        ]);
    }

    /**
     * Get paginated list of projects
     */
    public function index(Request $request): JsonResponse
    {
        $query = Project::query()
            ->with('programme', 'organisation')
            ->where('org_id', $request->user()->org_id);

        // Filters
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }
        if ($request->has('programme_id')) {
            $query->where('programme_id', $request->programme_id);
        }

        // Search by name
        if ($request->has('search')) {
            $query->where('name', 'like', '%' . $request->search . '%');
        }

        $projects = $query->paginate($request->get('per_page', 15));

        return response()->json([
            'data' => ProjectResource::collection($projects),
            'meta' => [
                'total' => $projects->total(),
                'per_page' => $projects->perPage(),
                'current_page' => $projects->currentPage(),
                'last_page' => $projects->lastPage(),
            ],
        ]);
    }

    /**
     * Create a new project
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'budget_total' => 'required|numeric|min:0',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date',
            'programme_id' => 'nullable|exists:programmes,id',
            // Partie E: drives the KPI/risk AI suggestions and the "+" extra
            // fields picker (config/project_types.php) — nullable for
            // backward compatibility with the pre-Partie-E creation flow.
            'project_type' => ['nullable', Rule::in(array_keys(config('project_types.options')))],
            // Type-specific fields (config/project_types.php extra_fields),
            // rendered dynamically by DynamicFormField.vue — shape varies per
            // type, so no per-key validation here (same leniency as
            // FieldForm.schema_json).
            'custom_fields' => 'nullable|array',
            'member_ids' => 'nullable|array',
            'member_ids.*' => 'exists:users,id',
        ]);

        $memberIds = $validated['member_ids'] ?? [];
        unset($validated['member_ids']);

        $project = Project::create([
            ...$validated,
            'org_id' => $request->user()->org_id,
            'status' => 'planning',
        ]);

        if (!empty($memberIds)) {
            $project->members()->sync($memberIds);
        }

        // Non-blocking: budget/risk AI suggestions are generated in the
        // background so project creation itself isn't slowed down by them.
        // Only dispatched when a project_type is set — AIService rejects
        // suggestion generation for type-less projects (Partie E.5), and a
        // queued job failing on every type-less project would just pile up
        // in failed_jobs for no benefit.
        //
        // KPIs are deliberately NOT suggested here (GenerateKpiSuggestionsJob
        // stays in the codebase but unwired) — a project's KPIs are instead
        // fully automatic, one aggregated 'financial' KPI and one aggregated
        // 'activity' KPI per project, created the moment there's any real
        // budget or activity data to compute them from (see BudgetLine::
        // booted(), Project::booted(), Activity::booted()). No suggestion
        // step, no manual form: nothing to accept/reject/type by hand.
        if ($project->project_type) {
            GenerateBudgetSuggestionsJob::dispatch($project->id);
            GenerateRiskSuggestionsJob::dispatch($project->id);
        }

        return response()->json([
            'message' => 'Project created successfully',
            'data' => new ProjectResource($project),
        ], 201);
    }

    /**
     * Get project details
     */
    public function show(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $project->load(['activities', 'kpis', 'budgetLines', 'risks', 'members']);

        return response()->json([
            'data' => new ProjectResource($project),
        ]);
    }

    /**
     * Update a project
     */
    public function update(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('update', $project);

        $validated = $request->validate([
            'name' => 'string|max:255',
            'description' => 'nullable|string',
            'budget_total' => 'numeric|min:0',
            'start_date' => 'date',
            'end_date' => 'date|after:start_date',
            'status' => 'in:planning,active,on_hold,completed,cancelled',
            // Partie E.5: lets a legacy project (created before project_type
            // existed) get one assigned after the fact, from the same
            // selection screen as project creation.
            'project_type' => ['nullable', Rule::in(array_keys(config('project_types.options')))],
            // Per-project GPS plausibility bounds for field-collection fraud checks
            // (EvidenceValidationService) — set all four to null to disable the check.
            'reference_lat_min' => 'nullable|numeric|between:-90,90',
            'reference_lat_max' => 'nullable|numeric|between:-90,90',
            'reference_lng_min' => 'nullable|numeric|between:-180,180',
            'reference_lng_max' => 'nullable|numeric|between:-180,180',
        ]);

        $project->update($validated);

        return response()->json([
            'message' => 'Project updated successfully',
            'data' => new ProjectResource($project),
        ]);
    }

    /**
     * Delete (archive) a project
     */
    public function destroy(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('delete', $project);

        $project->delete();

        return response()->json([
            'message' => 'Project archived successfully',
        ]);
    }

    /**
     * POST /api/v1/projects/{project}/team
     * Add an organisation member to the project team. Same permission as
     * editing the project (coordinator/se_manager/super_admin).
     */
    public function addTeamMember(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('update', $project);

        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
        ]);

        $user = User::find($validated['user_id']);
        if ($user->org_id !== $project->org_id) {
            abort(422, "Cet utilisateur n'appartient pas à l'organisation du projet.");
        }

        $project->members()->syncWithoutDetaching([$user->id]);

        return response()->json([
            'message' => 'Membre ajouté à l\'équipe du projet',
            'data' => new ProjectResource($project->load('members')),
        ], 201);
    }

    /**
     * DELETE /api/v1/projects/{project}/team/{user}
     * Removing a member is always allowed, even with activities already
     * assigned — those activities cascade back to "unassigned" (responsible_id
     * and the assignees pivot both cleared) rather than being blocked or
     * having their history erased. AI-generated activity reports are
     * untouched (ActivityReport never references the assignee).
     */
    public function removeTeamMember(Project $project, User $user): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('update', $project);

        $project->members()->detach($user->id);

        $activityIds = Activity::where('project_id', $project->id)->pluck('id');
        Activity::where('project_id', $project->id)
            ->where('responsible_id', $user->id)
            ->update(['responsible_id' => null]);
        DB::table('activity_user')
            ->where('user_id', $user->id)
            ->whereIn('activity_id', $activityIds)
            ->delete();

        return response()->json([
            'message' => 'Membre retiré de l\'équipe du projet',
            'data' => new ProjectResource($project->load('members')),
        ]);
    }

    /**
     * Get project dashboard summary
     */
    public function dashboard(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $completedActivities = $project->activities()->where('status', 'completed')->count();
        $totalActivities = $project->activities()->count();
        $onTrackKPIs = $project->kpis()->get()->filter(fn($kpi) => $kpi->isOnTrack())->count();

        return response()->json([
            'data' => [
                'project' => new ProjectResource($project),
                'activities' => [
                    'completed' => $completedActivities,
                    'total' => $totalActivities,
                    'percentage' => $totalActivities > 0 ? ($completedActivities / $totalActivities) * 100 : 0,
                ],
                'kpis' => [
                    'on_track' => $onTrackKPIs,
                    'total' => $project->kpis()->count(),
                ],
                'budget' => [
                    'allocated' => $project->budgetLines()->sum('allocated'),
                    'spent' => $project->budgetLines()->sum('spent'),
                ],
                'risks' => [
                    'count' => $project->risks()->count(),
                    'critical' => $project->risks()->where('score', '>=', 20)->count(),
                ],
            ]
        ]);
    }

    /**
     * Get project risk score (AI-based)
     */
    public function riskScore(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        // Simple risk calculation (to be enhanced with AI)
        $risks = $project->risks()->get();
        $avgRiskScore = $risks->avg('score') ?? 0;

        return response()->json([
            'project_id' => $project->id,
            'risk_score' => $avgRiskScore,
            'risk_level' => $this->getRiskLevel($avgRiskScore),
            'risks_count' => $risks->count(),
        ]);
    }

    /**
     * KPI de Performance et d'Impact (catégorie 3) : taux d'atteinte des
     * objectifs (déjà exposé ailleurs — voir kpis.vue et le dashboard
     * SE-manager — repris ici pour composer le score d'impact), score
     * d'impact du projet (composite, aucune notion préexistante ailleurs
     * dans le code) et bénéficiaires atteints vs cible.
     */
    public function performanceKpis(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        // Excludes the two automatic aggregate KPIs ('financial'/'activity'
        // — see KPI::syncFromBudget()/syncFromActivities()): they already
        // have their own dedicated signal below (activity_execution_rate,
        // the Finance module) — folding them into "average KPI performance"
        // would double-count activity execution and let budget consumption
        // (not inherently a good thing) inflate the impact score.
        $kpis = $project->kpis()->where('type', 'project')->get();
        $avgKpiPerformance = $kpis->count()
            ? round($kpis->avg(fn ($k) => min($k->calculatePerformance(), 100)), 1)
            : 0;

        $activities = $project->activities()->get();
        $totalActivities = $activities->count();
        $completedActivities = $activities->where('status', 'completed');
        $executionRate = $totalActivities > 0
            ? round(($completedActivities->count() / $totalActivities) * 100, 1)
            : 0;
        $onTime = $completedActivities->filter(fn ($a) => $a->end_date && $a->updated_at && $a->updated_at->lte($a->end_date))->count();
        $deadlineComplianceRate = $completedActivities->count() > 0
            ? round(($onTime / $completedActivities->count()) * 100, 1)
            : 0;

        // Score composite : 50% atteinte des KPI + 30% exécution des
        // activités + 20% respect des échéances (validé avec l'utilisateur —
        // pas de précédent existant pour ce score avant ce chantier).
        $impactScore = round(($avgKpiPerformance * 0.5) + ($executionRate * 0.3) + ($deadlineComplianceRate * 0.2), 1);

        // Heuristique par nom : aucun champ structuré ne distingue les KPI
        // "bénéficiaires" des autres — on repère les modèles connus de
        // config/project_types.php (bénéficiaires/personnes formées ou
        // touchées/participants). Approximatif si un KPI est renommé.
        $beneficiaryKpis = $kpis->filter(
            fn ($k) => preg_match('/bénéficiaire|personnes?\s+(formée|touchée)|participants?/ui', $k->name)
        );

        return response()->json(['data' => [
            'goal_achievement_rate' => $avgKpiPerformance,
            'impact_score' => min($impactScore, 100),
            'activity_execution_rate' => $executionRate,
            'deadline_compliance_rate' => $deadlineComplianceRate,
            'beneficiaries_reached' => (float) $beneficiaryKpis->sum('current_value'),
            'beneficiaries_target' => (float) $beneficiaryKpis->sum('target_value'),
            'beneficiaries_rate' => $beneficiaryKpis->sum('target_value') > 0
                ? round(($beneficiaryKpis->sum('current_value') / $beneficiaryKpis->sum('target_value')) * 100, 1)
                : null,
            'beneficiaries_kpi_count' => $beneficiaryKpis->count(),
        ]]);
    }

    /**
     * Duplicate a project
     */
    public function duplicate(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate([
            'new_name' => 'required|string|max:255',
            'new_start_date' => 'required|date',
        ]);

        // Create new project
        $newProject = $project->replicate();
        $newProject->name = $validated['new_name'];
        $newProject->start_date = $validated['new_start_date'];
        // Calculate new end date based on duration
        $duration = $project->end_date->diffInDays($project->start_date);
        $newProject->end_date = $newProject->start_date->addDays($duration);
        $newProject->save();

        return response()->json([
            'message' => 'Project duplicated successfully',
            'data' => new ProjectResource($newProject),
        ], 201);
    }

    /**
     * Get risk level label for an average of Risk.score values (each capped
     * at 25 = 5×5 probability × impact) — thresholds must match
     * Risk::CRITICAL_THRESHOLD/HIGH_THRESHOLD/MEDIUM_THRESHOLD, not a 0-100
     * scale the average can never reach.
     */
    private function getRiskLevel($score): string
    {
        if ($score >= \App\Models\Risk::CRITICAL_THRESHOLD) return 'CRITICAL';
        if ($score >= \App\Models\Risk::HIGH_THRESHOLD) return 'HIGH';
        if ($score >= \App\Models\Risk::MEDIUM_THRESHOLD) return 'MEDIUM';
        return 'LOW';
    }
}
