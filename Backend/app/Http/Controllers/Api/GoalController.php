<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Jobs\GenerateActivitySuggestionsJob;
use App\Models\Activity;
use App\Models\ActivitySuggestion;
use App\Models\Goal;
use App\Models\KPI;
use App\Models\Project;
use App\Services\AIService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group ✅ Objectifs (OKR)
 *
 * Module "Objectifs" distinct des KPI : un Goal représente un objectif qualitatif
 * ou stratégique dont la progression est calculée automatiquement à partir des
 * activités ET des KPI qui lui sont liés (voir Goal::getProgressPercentAttribute).
 */
class GoalController extends \App\Http\Controllers\Controller
{
    use AuthorizesOrganisation;

    private const WITH = [
        'goalGroup',
        'owner:id,name',
        // goal_id must be selected — activities() is now a hasMany (Activity.
        // goal_id, mandatory), not the old goal_activity pivot; Eloquent
        // needs the FK present in a partial column list to match rows back
        // to their parent Goal.
        'activities:id,project_id,goal_id,name,status,progress,start_date,end_date,responsible_id',
        'activities.responsible:id,name',
        // Was previously missing here, forcing the frontend to run a second
        // request (GET .../activities) just to backfill assignees onto
        // these same nested activities and reconcile the two responses
        // (Frontend/app/pages/projects/[id].vue loadGoals()/loadActivities()).
        'activities.assignees:id,name,role',
        // Partie 1 of the activity-tracking additions: the project page's
        // activity card shows the automatic closure report (type='closure')
        // once completed — only ever one row of that type per activity (see
        // Activity::generateClosureReport()), but on-demand reports can
        // accumulate, so this can return more than one row per activity.
        'activities.reports:id,activity_id,type,content,manual_notes,generated_at',
        'kpis:id,name,unit,target_value,current_value',
    ];

    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $goals = $project->goals()->with(self::WITH)->get();

        return response()->json(['data' => $goals]);
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'goal_group_id' => 'nullable|exists:goal_groups,id',
            'owner_id' => 'nullable|exists:users,id',
            'due_date' => 'nullable|date|after_or_equal:today',
            'status' => [Rule::in(['not_started', 'in_progress', 'achieved', 'late'])],
            // Plan §E — omis, le défaut 'result' s'applique (comportement
            // historique : tout objectif créé sans précision porte des
            // activités, comme avant l'existence de ce champ).
            'level' => ['sometimes', Rule::in(Goal::LEVELS)],
            'parent_goal_id' => [
                'nullable',
                Rule::exists('goals', 'id')->where('project_id', $project->id),
            ],
        ]);

        // refresh() so DB-only defaults (level='result' when omitted) come
        // back in the response instead of the in-memory null create() left
        // unset — same pattern as ActivityController::store().
        $goal = $project->goals()->create($validated)->refresh();

        // No auto-generated tracking KPI: it produced permanently-unused
        // "0%" KPIs when nobody remembered to record a measurement (the
        // typical case). Manual KPI creation (KPIController::store(),
        // coordinator/se_manager/super_admin) plus syncKpis() below remain
        // the way to attach a KPI to a goal, only when one is actually
        // meaningful for it.
        $goal->load(self::WITH);

        return response()->json(['message' => 'Objectif créé', 'data' => $goal], 201);
    }

    public function update(Request $request, Project $project, Goal $goal): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($goal->project_id !== $project->id, 404);

        $validated = $request->validate([
            'title' => 'string|max:255',
            'description' => 'nullable|string|max:2000',
            'goal_group_id' => 'nullable|exists:goal_groups,id',
            'owner_id' => 'nullable|exists:users,id',
            'due_date' => 'nullable|date',
            'status' => [Rule::in(['not_started', 'in_progress', 'achieved', 'late'])],
            'level' => ['sometimes', Rule::in(Goal::LEVELS)],
            'parent_goal_id' => [
                'sometimes',
                'nullable',
                Rule::exists('goals', 'id')->where('project_id', $project->id),
            ],
        ]);

        if (($validated['level'] ?? $goal->level) !== 'result' && $goal->activities()->exists()) {
            abort(422, "Impossible de changer le niveau : cet objectif a des activités liées, réservées au niveau \"Résultat Attendu\".");
        }

        if (($validated['parent_goal_id'] ?? null) === $goal->id) {
            abort(422, 'Un objectif ne peut pas être son propre parent.');
        }

        $goal->update($validated);

        return response()->json(['message' => 'Objectif mis à jour', 'data' => $goal->load(self::WITH)]);
    }

    public function destroy(Project $project, Goal $goal): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($goal->project_id !== $project->id, 404);

        // goal_id is mandatory on Activity — a goal can't be deleted out
        // from under activities that structurally need one. The coordinator
        // must move them to another Objectif first (syncActivities below).
        if ($goal->activities()->exists()) {
            abort(422, "Cet objectif a encore des activités liées — réassignez-les à un autre objectif avant de le supprimer.");
        }

        $goal->delete();

        return response()->json(['message' => 'Objectif supprimé']);
    }

    /**
     * PUT /api/v1/projects/{project}/goals/{goal}/activities
     * Assigne les activités listées à cet objectif. Depuis que goal_id est
     * obligatoire sur Activity, ce n'est plus un sync many-to-many (il
     * n'existe plus de "détacher sans remplacer") : une activité omise de la
     * liste garde simplement l'objectif auquel elle appartient déjà —
     * seules celles listées sont déplacées/assignées ici.
     */
    public function syncActivities(Request $request, Project $project, Goal $goal): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($goal->project_id !== $project->id, 404);

        $validated = $request->validate([
            'activity_ids' => 'array',
            'activity_ids.*' => 'integer|exists:activities,id',
        ]);

        $validIds = Activity::where('project_id', $project->id)
            ->whereIn('id', $validated['activity_ids'] ?? [])
            ->pluck('id');

        Activity::whereIn('id', $validIds)->update(['goal_id' => $goal->id]);

        return response()->json(['message' => 'Activités liées mises à jour', 'data' => $goal->load('activities:id,goal_id,name,status')]);
    }

    /**
     * PUT /api/v1/projects/{project}/goals/{goal}/kpis
     * Remplace la liste des KPI liés à cet objectif — seconde source (avec les
     * activités) de la progression auto-calculée (voir Goal::getProgressPercentAttribute).
     */
    public function syncKpis(Request $request, Project $project, Goal $goal): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($goal->project_id !== $project->id, 404);

        $validated = $request->validate([
            'kpi_ids' => 'array',
            'kpi_ids.*' => 'integer|exists:kpis,id',
        ]);

        $validIds = KPI::where('project_id', $project->id)
            ->whereIn('id', $validated['kpi_ids'] ?? [])
            ->pluck('id');

        $goal->kpis()->sync($validIds);

        return response()->json(['message' => 'KPI liés mis à jour', 'data' => $goal->load('kpis:id,name,unit,target_value,current_value')]);
    }

    /**
     * Plan §I — GET /api/v1/projects/{project}/goals/{goal}/activity-suggestions
     * Read-only, safe on every page load (never regenerates) — same
     * convention as RiskController::suggestions()/KPIController::suggestions().
     */
    public function activitySuggestions(Project $project, Goal $goal): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($goal->project_id !== $project->id, 404);

        return response()->json([
            'data' => ActivitySuggestion::where('goal_id', $goal->id)->where('status', 'pending')->get(),
        ]);
    }

    /**
     * POST /api/v1/projects/{project}/goals/{goal}/generate-activity-suggestions
     * Also the "Régénérer" button. Clears previous *pending* suggestions
     * first; accepted/rejected/modified ones are left alone as history.
     * Only "Résultat Attendu" goals can receive activities (see
     * ActivityController::store()), so suggesting activities for any other
     * level would produce something that can never actually be accepted.
     */
    public function generateActivitySuggestions(Project $project, Goal $goal, AIService $aiService): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($goal->project_id !== $project->id, 404);

        if ($goal->level !== 'result') {
            abort(422, "Seul un objectif de niveau \"Résultat Attendu\" peut recevoir des suggestions d'activités.");
        }

        ActivitySuggestion::where('goal_id', $goal->id)->where('status', 'pending')->delete();

        (new GenerateActivitySuggestionsJob($goal->id))->handle($aiService);

        return response()->json([
            'data' => ActivitySuggestion::where('goal_id', $goal->id)->where('status', 'pending')->get(),
        ]);
    }

    /**
     * POST /api/v1/activity-suggestions/{suggestion}/accept — creates the
     * real Activity. start_date/end_date are required here (not optional
     * overrides) since ActivityController::store() itself requires them and
     * an AI suggestion has no way to know real-world scheduling.
     */
    public function acceptActivitySuggestion(Request $request, ActivitySuggestion $suggestion): JsonResponse
    {
        $this->authorizeProject($suggestion->project);

        if ($suggestion->status !== 'pending') {
            abort(422, 'Cette suggestion a déjà été traitée.');
        }

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => 'required|date|after:start_date',
        ]);

        $finalName = $validated['name'] ?? $suggestion->name;
        $finalDescription = $validated['description'] ?? $suggestion->description;
        $wasModified = $finalName !== $suggestion->name || $finalDescription !== $suggestion->description;

        $activity = Activity::create([
            'project_id' => $suggestion->project_id,
            'goal_id' => $suggestion->goal_id,
            'name' => $finalName,
            'description' => $finalDescription,
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
        ])->refresh();

        $suggestion->update(['status' => $wasModified ? 'modified' : 'accepted']);

        return response()->json([
            'message' => 'Activité créée à partir de la suggestion IA',
            'data' => $activity,
        ], 201);
    }

    /**
     * POST /api/v1/activity-suggestions/{suggestion}/reject — nothing created.
     */
    public function rejectActivitySuggestion(ActivitySuggestion $suggestion): JsonResponse
    {
        $this->authorizeProject($suggestion->project);

        if ($suggestion->status !== 'pending') {
            abort(422, 'Cette suggestion a déjà été traitée.');
        }

        $suggestion->update(['status' => 'rejected']);

        return response()->json(['message' => 'Suggestion rejetée']);
    }
}
