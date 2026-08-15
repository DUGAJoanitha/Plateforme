<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectListResource;
use App\Http\Resources\ProjectResource;
use App\Jobs\GenerateBudgetSuggestionsJob;
use App\Jobs\GenerateRiskSuggestionsJob;
use App\Models\Activity;
use App\Models\Project;
use App\Models\User;
use App\Support\Currencies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * @group 📁 Projets
 *
 * Gestion des projets, dashboard, et duplication. Tous les endpoints nécessitent une authentification.
 */
class ProjectController extends Controller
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

        // Same restriction as AuthorizesOrganisation::authorizeProject() —
        // a partner/bailleur must only ever see the project(s) they
        // actually fund, never every project in the org. Without this, the
        // list showed every project (org-wide, like any other role), so a
        // partner could pick one they don't fund from e.g. the Reports
        // project selector and only find out via a 403 ("Unauthorized
        // access to this project") after trying to generate it — the list
        // and the per-project check disagreed about what they can reach.
        if ($request->user()->role === 'partner') {
            $query->whereHas('members', fn ($q) => $q->where('users.id', $request->user()->id));
        }

        // Plan §2.2 — ?include_archived=true|false|only (défaut false =
        // comportement actuel inchangé : seuls les projets actifs).
        // NB : $request->string() renvoie un Stringable, jamais === à une
        // string brute — d'où le (string) explicite.
        $includeArchived = (string) $request->string('include_archived', 'false');
        if ($includeArchived === 'only') {
            $query->onlyTrashed();
        } elseif ($includeArchived === 'true') {
            // Neither branch previously ran for 'true': the query kept the
            // default SoftDeletes scope (archived excluded) instead of
            // actually including them — 'true' behaved identically to 'false'.
            $query->withTrashed();
        } else {
            $query->whereNull('projects.deleted_at');
        }

        // Filters
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }
        if ($request->has('programme_id')) {
            $query->where('programme_id', $request->programme_id);
        }

        // Search by name
        if ($request->has('search')) {
            $query->where('name', 'like', '%'.$request->search.'%');
        }

        $projects = $query->paginate($request->get('per_page', 15));

        return response()->json([
            'data' => ProjectListResource::collection($projects),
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
        $this->authorize('create', Project::class);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'budget_total' => 'required|numeric|min:0',
            // start_date has no lower bound on purpose — antidating a project
            // whose real-world start predates its entry on the platform is
            // allowed. end_date has two independent floors: after its own
            // start_date (unconditional), and never before today — a
            // project can't be created already finished.
            'start_date' => 'required|date',
            'end_date' => 'required|date|after:start_date|after_or_equal:today',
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
            // Plan §1.5 — bailleur & zone géographique : optionnels à la
            // création (la création sans eux reste identique).
            'funder_name' => 'nullable|string|max:255',
            'geographic_zone' => 'nullable|string|max:255',
            // Plan §B.7 — omis, le défaut 'XOF' de la migration s'applique.
            'reference_currency' => ['sometimes', Rule::in(Currencies::CODES)],
        ]);

        $memberIds = $validated['member_ids'] ?? [];
        unset($validated['member_ids']);

        $project = Project::create([
            ...$validated,
            'org_id' => $request->user()->org_id,
            'status' => 'planning',
        ]);

        if (! empty($memberIds)) {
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

        // ProjectResource only ever reads 'members' (and 'programme') via
        // whenLoaded() — activities/kpis/budgetLines/risks were being
        // eager-loaded in full on every project-detail view and never
        // serialized, wasted queries and memory.
        $project->load(['members']);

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
            // Plan §1.5 — bailleur & zone géographique (nullable, additif) :
            // jamais requis, pour ne pas casser la mise à jour de projets qui
            // ne les renseignent pas.
            'funder_name' => 'nullable|string|max:255',
            'geographic_zone' => 'nullable|string|max:255',
            'reference_currency' => ['sometimes', Rule::in(Currencies::CODES)],
        ]);

        // Plan §2.3 — restriction champ par champ pour le Coordinateur : il
        // garde la capacité globale d'éditer name/description/status/etc.,
        // mais budget_total et les dates de cadrage restent la prérogative
        // du Responsable S&E / super_admin. Les clés sont retirées
        // silencieusement du payload (pas de rejet brutal d'un formulaire
        // existant qui les enverrait).
        if ($request->user()->role === 'coordinator') {
            unset($validated['budget_total'], $validated['start_date'], $validated['end_date']);
        }

        $project->update($validated);

        return response()->json([
            'message' => 'Project updated successfully',
            'data' => new ProjectResource($project),
        ]);
    }

    /**
     * Delete (archive) a project
     *
     * Plan §2.1 — suppression conditionnelle vs archivage : si le projet
     * n'a NI activité NI dépense, le delete est définitif (forceDelete —
     * comportement nouveau, "toléré" par le cahier des charges). Sinon,
     * comportement actuel inchangé : soft-delete (archivage).
     */
    public function destroy(Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('delete', $project);

        $hasContent = $project->activities()->exists()
            || $project->budgetLines()->whereHas('expenses')->exists();

        if ($hasContent) {
            $project->delete();

            return response()->json([
                'message' => 'Project archived successfully',
                'deleted_permanently' => false,
            ]);
        }

        $project->forceDelete();

        return response()->json([
            'message' => 'Project deleted permanently (no activities or expenses)',
            'deleted_permanently' => true,
        ]);
    }

    /**
     * POST /api/v1/projects/{project}/restore
     * Plan §2.1 — restauration d'un projet archivé. Gate par
     * ProjectPolicy::restore() (super_admin uniquement). Le paramètre est
     * bindé via `trashedProject` (routes/api.php) pour que le route model
     * binding retrouve aussi les projets soft-deletés.
     */
    public function restore(Project $trashedProject): JsonResponse
    {
        $this->authorizeProject($trashedProject);
        $this->authorize('restore', $trashedProject);

        $trashedProject->restore();

        return response()->json([
            'message' => 'Project restored successfully',
            'data' => new ProjectResource($trashedProject),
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
        $onTrackKPIs = $project->kpis()->get()->filter(fn ($kpi) => $kpi->isOnTrack())->count();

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
            ],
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
}
