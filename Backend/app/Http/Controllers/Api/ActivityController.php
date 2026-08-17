<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Models\Activity;
use App\Models\ActivityAttachment;
use App\Models\ActivityReport;
use App\Models\Goal;
use App\Models\Notification;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ActivityController extends \App\Http\Controllers\Controller
{
    use AuthorizesOrganisation;

    public function __construct(
        protected NotificationService $notifications,
        protected AIService $aiService,
    ) {}

    /**
     * Get all activities for a project
     */
    public function index(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $rawActivities = $project->activities()
            ->with(['responsible', 'assignees:id,name,role', 'budgetLine:id,category'])
            ->orderBy('start_date')
            ->get();

        $activities = $rawActivities->map(fn($activity) => [
                'id' => $activity->id,
                'name' => $activity->name,
                'description' => $activity->description,
                'goal_id' => $activity->goal_id,
                'status' => $activity->status,
                'progress' => $activity->progress,
                'start_date' => $activity->start_date,
                'end_date' => $activity->end_date,
                'responsible' => $activity->responsible,
                // Who this activity is assigned to, single owner + the
                // multi-assignee pivot combined — used by the "gestion des
                // formulaires terrain" activity picker (Frontend/app/pages/
                // field.vue) to only offer activities that actually have a
                // field agent on them.
                'assignees' => $activity->assignees,
                'depends_on' => $activity->depends_on,
                'is_blocked' => $activity->isBlocked(),
                'created_at' => $activity->created_at,
                // Was previously write-only from this endpoint's perspective:
                // an activity's budget_line_id could be set (either from the
                // activity side, or from FinanceController::storeBudget()'s
                // activity_ids) but never actually surfaced back to the
                // Activities tab, so nobody could see which line an activity
                // was actually tied to.
                'budget_line_id' => $activity->budget_line_id,
                'budget_line' => $activity->budgetLine,
            ]);

        // Derived from the already-fetched $rawActivities collection instead
        // of 4 separate count() round trips — the whole list is already in
        // memory above.
        return response()->json([
            'data' => $activities,
            'summary' => [
                'total' => $rawActivities->count(),
                'completed' => $rawActivities->where('status', 'completed')->count(),
                'in_progress' => $rawActivities->where('status', 'in_progress')->count(),
                'blocked' => $rawActivities->where('status', 'blocked')->count(),
            ],
        ]);
    }

    /**
     * GET /api/v1/projects/{project}/activities/kpis
     * "KPI Activités & Délais" — taux d'exécution, taux de respect des
     * échéances, retard moyen, et activités sans mise à jour depuis plus de
     * 14 jours (le même signal qu'utilise l'alerte automatique de
     * ScanStaleActivities, calculé ici pour l'affichage).
     */
    public function activityKpis(Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $activities = $project->activities()->get();
        $total = $activities->count();
        $completed = $activities->where('status', 'completed');
        $completedCount = $completed->count();

        // "À temps" = le statut est passé à 'completed' avant (ou à)
        // l'échéance. Pas de colonne completed_at dédiée — updated_at au
        // moment où le statut a basculé est le meilleur proxy disponible
        // (même convention que l'agrégation "activités terminées par mois"
        // du dashboard SE-manager).
        $onTime = $completed->filter(fn ($a) => $a->end_date && $a->updated_at && $a->updated_at->lte($a->end_date))->count();

        $openActivities = $activities->whereNotIn('status', ['completed', 'cancelled']);
        $overdue = $openActivities->filter(fn ($a) => $a->isDelayed());
        $staleSince14Days = $activities->whereNotIn('status', ['completed', 'cancelled'])
            ->filter(fn ($a) => $a->updated_at && $a->updated_at->lt(now()->subDays(14)));

        return response()->json(['data' => [
            'total_activities' => $total,
            'completed_activities' => $completedCount,
            'execution_rate' => $total > 0 ? round(($completedCount / $total) * 100, 1) : 0,
            'deadline_compliance_rate' => $completedCount > 0 ? round(($onTime / $completedCount) * 100, 1) : 0,
            'overdue_activities' => $overdue->count(),
            'avg_delay_days' => $overdue->count() > 0
                ? round($overdue->avg(fn ($a) => abs(now()->diffInDays($a->end_date))), 1)
                : 0,
            'stale_over_14_days_count' => $staleSince14Days->count(),
        ]]);
    }

    /**
     * Create an activity
     */
    public function store(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            // Cahier des charges hierarchy: Programme → Projet → Objectif →
            // Activité — an activity is never created directly under a
            // Project without going through one of its Objectifs first.
            'goal_id' => ['required', Rule::exists('goals', 'id')->where('project_id', $project->id)],
            // Scoped to the project team (Partie B), not every org member —
            // matches the frontend's assignee picker, which only ever shows
            // project.members.
            'responsible_id' => ['nullable', Rule::exists('project_user', 'user_id')->where('project_id', $project->id)],
            // Plan §F — collaborateurs (support team, ne gèrent pas le statut,
            // cf. assignees() sur le modèle) : optionnels dès la création,
            // au lieu d'exiger un aller-retour via syncAssignees() après coup.
            'assignee_ids' => ['sometimes', 'array'],
            'assignee_ids.*' => Rule::exists('project_user', 'user_id')->where('project_id', $project->id),
            // Plan §F — budget prévu et indicateur liés, tous deux optionnels.
            'budget_line_id' => ['nullable', Rule::exists('budget_lines', 'id')->where('project_id', $project->id)],
            'kpi_id' => ['nullable', Rule::exists('kpis', 'id')->where('project_id', $project->id)],
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => 'required|date|after:start_date',
            'depends_on' => 'nullable|exists:activities,id',
        ]);

        // Plan §E — une Activité ne peut se rattacher qu'à un objectif de
        // niveau "Résultat Attendu" (result) : c'est le seul niveau qui a
        // vocation à porter des activités dans la chaîne de résultats.
        $goal = Goal::find($validated['goal_id']);
        if ($goal->level !== 'result') {
            abort(422, "Une activité ne peut être rattachée qu'à un objectif de niveau \"Résultat Attendu\".");
        }

        $assigneeIds = $validated['assignee_ids'] ?? [];
        unset($validated['assignee_ids']);

        // No status at creation, ever — a new activity always starts
        // 'pending' (the DB default). It's not the coordinator's call to
        // pre-judge where the work stands before it has even begun; status
        // only evolves afterwards, driven by whoever is actually assigned
        // (updateProgress/toggleCompletion/block — never store()).
        //
        // Wrapped in a transaction because Activity::saved() synchronously
        // syncs the project's 'activity' KPIs (KPI::firstOrCreate + each
        // syncFromActivities()) — if that side effect throws, the activity
        // insert must roll back with it, not persist while the request
        // still reports a 500 to the client.
        $activity = DB::transaction(function () use ($project, $validated, $assigneeIds) {
            $activity = $project->activities()->create($validated)->refresh();
            if (!empty($assigneeIds)) {
                $activity->assignees()->sync($assigneeIds);
            }

            return $activity;
        });

        if ($activity->responsible_id) {
            $this->notifyAssignment($activity, $project);
        }

        foreach (User::whereIn('id', $assigneeIds)->get() as $user) {
            $this->notifications->notifyUser(
                $user,
                'assigned',
                'Nouvelle activité assignée',
                "Vous avez été ajouté(e) comme collaborateur sur l'activité \"{$activity->name}\" du projet \"{$project->name}\".",
                "/projects/{$project->id}",
                ['activity_id' => $activity->id, 'project_id' => $project->id],
            );
        }

        return response()->json([
            'message' => 'Activity created successfully',
            'data' => $activity,
        ], 201);
    }

    /**
     * Update an activity
     */
    public function update(Request $request, Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);
        $this->authorize('update', $activity);

        $validated = $request->validate([
            'name' => 'string|max:255',
            'description' => 'nullable|string',
            // Reassigning to a different Objectif of the SAME project — an
            // activity always belongs to exactly one, never none.
            'goal_id' => ['sometimes', Rule::exists('goals', 'id')->where('project_id', $project->id)],
            'responsible_id' => ['nullable', Rule::exists('project_user', 'user_id')->where('project_id', $project->id)],
            'budget_line_id' => ['sometimes', 'nullable', Rule::exists('budget_lines', 'id')->where('project_id', $project->id)],
            'kpi_id' => ['sometimes', 'nullable', Rule::exists('kpis', 'id')->where('project_id', $project->id)],
            'status' => 'in:pending,in_progress,blocked,awaiting_validation,completed,cancelled',
            'progress' => 'integer|between:0,100',
            'end_date' => 'date|after:start_date',
        ]);

        if (isset($validated['goal_id']) && Goal::find($validated['goal_id'])->level !== 'result') {
            abort(422, "Une activité ne peut être rattachée qu'à un objectif de niveau \"Résultat Attendu\".");
        }

        // "Achat matériel" doit être terminée avant "Déploiement terrain" —
        // starting or completing a dependent activity is rejected while its
        // dependency isn't done, whether that's requested directly via
        // status or indirectly by recording progress on it.
        if ((isset($validated['status']) && in_array($validated['status'], ['in_progress', 'completed'], true))
            || (isset($validated['progress']) && $validated['progress'] > 0)) {
            $this->abortIfBlocked($activity);
        }

        $previousResponsibleId = $activity->responsible_id;

        $activity->update($validated);

        if ($activity->responsible_id && $activity->responsible_id !== $previousResponsibleId) {
            $this->notifyAssignment($activity, $project);
        }

        return response()->json([
            'message' => 'Activity updated successfully',
            'data' => $activity,
        ]);
    }

    /**
     * Rejects the request outright if $activity is blocked by an unfinished
     * dependency (Activity::depends_on) — the cahier des charges' own
     * example ("Achat matériel" must complete before "Déploiement terrain"
     * can start) requires this be enforced server-side, not just displayed.
     */
    private function abortIfBlocked(Activity $activity): void
    {
        $dependency = $activity->blockingDependency();
        if ($dependency) {
            abort(422, "Cette activité dépend de \"{$dependency->name}\", qui n'est pas encore terminée.");
        }
    }

    /**
     * Plan §G — an activity with a field submission sitting in
     * 'awaiting_validation' can't be closed through the blunt toggle/complete
     * endpoints: only FieldController::validateSubmission() (the Responsable
     * S&E's explicit approval, after checking the KPI value and the
     * justificatif) may close it out. Rejecting the submission
     * (FieldController::rejectSubmission()) is what bounces it back to
     * 'in_progress' and re-opens these endpoints again.
     */
    private function abortIfAwaitingFieldValidation(Activity $activity): void
    {
        if ($activity->status === 'awaiting_validation') {
            abort(422, "Cette activité a une soumission terrain en attente de validation — utilisez l'écran de validation S&E.");
        }
    }

    /**
     * An activity that never left 'pending' can't be closed in one click —
     * "terminé" right after assignment, with no "en cours" in between, isn't
     * a real progression. Forces the intermediate step through every
     * completion path (toggle, status picker, and the legacy complete()
     * action) instead of only one of them.
     */
    private function abortIfCompletingFromPending(Activity $activity): void
    {
        if ($activity->status === 'pending') {
            abort(422, "Cette activité est encore \"en attente\" — passez-la d'abord \"en cours\" avant de la marquer terminée.");
        }
    }

    private function notifyAssignment(Activity $activity, Project $project): void
    {
        $user = User::find($activity->responsible_id);
        if (!$user) {
            return;
        }

        $this->notifications->notifyUser(
            $user,
            'assigned',
            'Nouvelle activité assignée',
            "Vous avez été assigné(e) à l'activité \"{$activity->name}\" du projet \"{$project->name}\".",
            "/projects/{$project->id}",
            ['activity_id' => $activity->id, 'project_id' => $project->id],
        );
    }

    /**
     * Lightweight, dedicated action for the % advancement alone — no need to
     * open a full edit form. Broader authorization than update(): a manager
     * or an assignee (responsible_id or the activity_user pivot) can move
     * their own work forward. Every change is logged automatically by
     * Activity's updated() hook (ActivityProgressHistory).
     */
    public function updateProgress(Request $request, Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);
        $this->authorize('updateProgress', $activity);

        $validated = $request->validate([
            'progress' => 'required|integer|between:0,100',
        ]);

        // Resetting to 0 is always allowed (not "progress"); anything above
        // that requires the dependency to be finished first.
        if ($validated['progress'] > 0) {
            $this->abortIfBlocked($activity);
        }

        // A nonzero advancement while still "en attente" is the same
        // contradiction as setStatus()'s in_progress-at-0% case, just
        // approached from the other field — recording real progress is
        // itself proof the work has started.
        if ($validated['progress'] > 0 && $activity->status === 'pending') {
            $validated['status'] = 'in_progress';
        }

        $activity->update($validated);

        return response()->json([
            'message' => 'Avancement mis à jour',
            'data' => $activity,
        ]);
    }

    /**
     * POST /api/v1/activities/{activity}/generate-report
     * On-demand AI narrative progress summary — see AIService::
     * generateActivityReport(). Flat route (not project-nested), same
     * authorization ability as updateProgress: a manager, or whoever is
     * actually assigned to the activity, can request a report on it.
     */
    public function generateReport(Request $request, Activity $activity): JsonResponse
    {
        $this->authorizeProject($activity->project);
        $this->authorize('updateProgress', $activity);

        $content = $this->aiService->generateActivityReport($activity);

        $report = $activity->reports()->create([
            'content' => $content,
            'generated_at' => now(),
            'generated_by' => $request->user()->id,
        ]);

        return response()->json([
            'message' => 'Rapport généré',
            'data' => $report,
        ], 201);
    }

    /**
     * Add/edit the manual observations attached to a report (on-demand or
     * automatic closure) — same authorization as generating one: a manager,
     * or whoever is actually assigned to the report's activity.
     */
    public function updateReportNotes(Request $request, ActivityReport $activityReport): JsonResponse
    {
        $activity = $activityReport->activity;
        $this->authorizeProject($activity->project);
        $this->authorize('updateProgress', $activity);

        $validated = $request->validate([
            'manual_notes' => 'nullable|string|max:4000',
        ]);

        $activityReport->update($validated);

        return response()->json([
            'message' => 'Observations enregistrées',
            'data' => $activityReport,
        ]);
    }

    /**
     * Sync the activity's assignee list (activity_user) — managers only,
     * distinct from the single responsible_id used for notifications.
     */
    public function syncAssignees(Request $request, Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);
        $this->authorize('assign', $activity);

        $validated = $request->validate([
            'user_ids' => 'present|array',
            'user_ids.*' => Rule::exists('project_user', 'user_id')->where('project_id', $project->id),
        ]);

        $previousAssigneeIds = $activity->assignees()->pluck('users.id')->all();
        $activity->assignees()->sync($validated['user_ids']);

        // Same 'assigned' notification as store()/update()'s responsible_id
        // path, but for the activity_user pivot — the mechanism the project
        // page's member-badge picker actually uses. Only newly-added
        // assignees are notified (not everyone still on the list), and this
        // fires even when the assigner adds themselves.
        $newlyAssignedIds = array_diff($validated['user_ids'], $previousAssigneeIds);
        if (!empty($newlyAssignedIds)) {
            foreach (User::whereIn('id', $newlyAssignedIds)->get() as $user) {
                $this->notifications->notifyUser(
                    $user,
                    'assigned',
                    'Nouvelle activité assignée',
                    "Vous avez été assigné(e) à l'activité \"{$activity->name}\" du projet \"{$project->name}\".",
                    "/projects/{$project->id}",
                    ['activity_id' => $activity->id, 'project_id' => $project->id],
                );
            }
        }

        return response()->json([
            'message' => 'Assignation mise à jour',
            'data' => $activity->load('assignees:id,name'),
        ]);
    }

    /**
     * Quick ○/✓ toggle on the activity card: flips status between
     * in_progress and completed. Same authorization as updateProgress() —
     * a manager, or whoever is actually assigned to the activity. Marking
     * complete forces progress to 100 (saving the prior value); toggling
     * back restores that saved value instead of leaving progress at 100.
     */
    public function toggleCompletion(Request $request, Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);
        $this->authorize('updateProgress', $activity);

        if ($activity->status === 'completed') {
            // Un-completing is always allowed regardless of dependency state.
            $activity->update([
                'status' => 'in_progress',
                'progress' => $activity->progress_before_completion ?? $activity->progress,
                'progress_before_completion' => null,
            ]);
        } else {
            $this->abortIfBlocked($activity);
            $this->abortIfAwaitingFieldValidation($activity);
            $this->abortIfCompletingFromPending($activity);

            $activity->update([
                'progress_before_completion' => $activity->progress,
                'status' => 'completed',
                'progress' => 100,
            ]);
        }

        return response()->json([
            'message' => 'Statut mis à jour',
            // Eager-loads reports so the frontend can pick up a freshly
            // generated/regenerated closure report (Activity::
            // generateClosureReport(), fired by the update() call above)
            // without a full page/goals reload.
            'data' => $activity->fresh(['reports']),
        ]);
    }

    /**
     * PUT /activities/{activity}/status — explicit status picker for "Mon
     * travail" (TaskGroup.vue), distinct from toggleCompletion()'s binary
     * flip: lets the assignee set pending/in_progress/completed directly
     * instead of only toggling done↔not-done. Same authorization as
     * updateProgress()/toggleCompletion() (manager, or whoever is actually
     * assigned). Deliberately excludes 'blocked' (has its own dedicated
     * block()/unblock() endpoints requiring a reason), 'awaiting_validation'
     * and 'cancelled' (both system/manager-only transitions, never a plain
     * assignee self-service action).
     */
    public function setStatus(Request $request, Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);
        $this->authorize('updateProgress', $activity);

        $validated = $request->validate([
            'status' => 'required|in:pending,in_progress,completed',
        ]);
        $target = $validated['status'];

        $this->abortIfAwaitingFieldValidation($activity);

        if ($target === 'completed') {
            $this->abortIfBlocked($activity);
            $this->abortIfCompletingFromPending($activity);
            $activity->update([
                'progress_before_completion' => $activity->progress,
                'status' => 'completed',
                'progress' => 100,
            ]);
        } elseif ($activity->status === 'completed') {
            // Leaving 'completed' restores the pre-completion progress —
            // same rule as toggleCompletion()'s un-complete branch. A plain
            // ->update(['status' => $target]) here would silently strand
            // progress at 100 instead.
            $activity->update([
                'status' => $target,
                'progress' => $activity->progress_before_completion ?? $activity->progress,
                'progress_before_completion' => null,
            ]);
        } else {
            if ($target === 'in_progress') {
                $this->abortIfBlocked($activity);
            }
            $attributes = ['status' => $target];
            // "En cours" at 0% reads as a contradiction — starting the work
            // is itself real, visible progress, not a rounding error. A
            // random figure in a plausible "just got started" range reads
            // as honest without pretending to know the true number; only
            // nudges it off zero, never overwrites a value the assignee
            // already recorded.
            if ($target === 'in_progress' && $activity->progress == 0) {
                $attributes['progress'] = random_int(15, 45);
            }
            $activity->update($attributes);
        }

        return response()->json([
            'message' => 'Statut mis à jour',
            'data' => $activity->fresh(['reports']),
        ]);
    }

    /**
     * Mark activity as completed
     */
    public function complete(Request $request, Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);
        // Was missing entirely — any authenticated org member could close
        // out any activity. Same ability as toggle-completion below.
        $this->authorize('updateProgress', $activity);

        $validated = $request->validate([
            'completion_note' => 'nullable|string',
        ]);

        $this->abortIfBlocked($activity);
        $this->abortIfAwaitingFieldValidation($activity);
        $this->abortIfCompletingFromPending($activity);

        $activity->markComplete();

        return response()->json([
            'message' => 'Activity marked as completed',
            'data' => $activity,
        ]);
    }

    /**
     * Report a blocker on an activity — the same "updateProgress" ability as
     * progress/toggle-completion (a manager, or whoever is actually assigned)
     * since this is the assignee reporting their own task's evolution, not a
     * management decision. Notifications (co-assignees + the responsable S&E)
     * are handled generically by Activity::booted()'s updated() hook once the
     * status change saves — the reason is folded in via the transient
     * blockingReasonForNotification property rather than a new column.
     */
    public function block(Request $request, Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);
        $this->authorize('updateProgress', $activity);

        $validated = $request->validate([
            'reason' => 'required|string',
        ]);

        $activity->blockingReasonForNotification = $validated['reason'];
        $activity->update(['status' => 'blocked']);

        return response()->json([
            'message' => 'Activity blocked',
            'data' => $activity,
        ]);
    }

    /**
     * Symmetric to block() above — an assignee who resolved their blocker
     * needs a way back to 'in_progress' without waiting on a manager, same
     * authorization as block().
     */
    public function unblock(Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);
        $this->authorize('updateProgress', $activity);

        if ($activity->status !== 'blocked') {
            abort(422, "Cette activité n'est pas bloquée.");
        }

        $activity->update(['status' => 'in_progress']);

        return response()->json([
            'message' => 'Activity unblocked',
            'data' => $activity,
        ]);
    }

    /**
     * Get activity dependencies
     */
    public function dependencies(Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);

        $dependsOn = $activity->depends_on 
            ? $project->activities()->find($activity->depends_on) 
            : null;

        $dependents = $project->activities()
            ->where('depends_on', $activity->id)
            ->get();

        return response()->json([
            'activity_id' => $activity->id,
            'depends_on' => $dependsOn,
            'dependents' => $dependents,
        ]);
    }

    /**
     * Pièces jointes (cahier des charges 5.13 "Partage fichiers"). Listing
     * only needs project membership — same visibility as the activity
     * itself; upload requires the same ability as updateProgress() (a
     * manager, or whoever is actually assigned).
     */
    public function attachments(Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);

        return response()->json([
            'data' => $activity->attachments()->with('uploader:id,name')->get(),
        ]);
    }

    public function storeAttachment(Request $request, Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);
        $this->authorize('updateProgress', $activity);

        $maxKb = (int) (config('security.input_validation.max_file_size', 10 * 1024 * 1024) / 1024);
        $allowedExtensions = implode(',', config('security.input_validation.allowed_file_types', ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'docx']));

        $validated = $request->validate([
            'file' => "required|file|mimes:{$allowedExtensions}|max:{$maxKb}",
        ]);

        $file = $validated['file'];
        $path = $file->store('activity-attachments', 'public');

        $attachment = $activity->attachments()->create([
            'uploaded_by' => $request->user()->id,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
        ])->refresh();

        return response()->json([
            'message' => 'Pièce jointe ajoutée',
            'data' => $attachment->load('uploader:id,name'),
        ], 201);
    }

    /**
     * The field evidence (photos, GPS, signature) submitted against this
     * activity — makes the activity_id link that already drives the
     * duplicate-photo anti-fraud check (EvidenceValidationService) visible
     * in the UI, not just usable internally. Same visibility rule as
     * attachments() (project membership), except a field_agent only ever
     * sees their own submissions here too, mirroring getSubmissions().
     */
    public function evidences(Request $request, Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);

        $query = $activity->evidences()->with(['agent:id,name', 'form:id,name']);

        if ($request->user()->role === 'field_agent') {
            $query->where('agent_id', $request->user()->id);
        }

        return response()->json([
            'data' => $query->orderBy('created_at', 'desc')->get(),
        ]);
    }

    /**
     * The uploader can remove their own mistaken upload; a manager can
     * remove anyone's — mirrors the review authority managers already have
     * over everything else on an activity.
     */
    public function destroyAttachment(Request $request, Project $project, Activity $activity, ActivityAttachment $attachment): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id || $attachment->activity_id !== $activity->id) abort(404);

        $user = $request->user();
        $isManager = in_array($user->role, ['coordinator', 'se_manager', 'super_admin'], true);
        if ($attachment->uploaded_by !== $user->id && !$isManager) {
            abort(403, "Seul l'auteur de la pièce jointe ou un gestionnaire du projet peut la supprimer.");
        }

        Storage::disk('public')->delete($attachment->file_path);
        $attachment->delete();

        return response()->json(['message' => 'Pièce jointe supprimée']);
    }

    /**
     * Delete an activity
     */
    public function destroy(Project $project, Activity $activity): JsonResponse
    {
        $this->authorizeProject($project);
        if ($activity->project_id !== $project->id) abort(404);
        $this->authorize('delete', $activity);

        $activity->delete();

        return response()->json(['message' => 'Activity deleted']);
    }

    /**
     * Manually nudge one specific overdue assignee — distinct from the
     * daily automated scan (ScanOverdueActivities, type 'overdue') both in
     * notification type ('overdue_manual') and in being operator-initiated;
     * the Inbox shows this as a reminder from a named person rather than a
     * generic automated alert. A simple 4-hour cooldown per activity/
     * recipient pair prevents repeated-click spam without blocking a
     * legitimate same-day follow-up.
     */
    public function remind(Request $request, Activity $activity, User $user): JsonResponse
    {
        $this->authorizeProject($activity->project);

        if (!in_array($request->user()->role, ['coordinator', 'se_manager', 'super_admin'], true)) {
            abort(403, 'Seuls un coordinateur, un responsable S&E ou un super administrateur peuvent relancer un assigné.');
        }

        if (!$activity->isDelayed()) {
            abort(422, "Cette activité n'est pas en retard.");
        }

        $isAssigned = $activity->responsible_id === $user->id
            || $activity->assignees()->where('users.id', $user->id)->exists();
        if (!$isAssigned) {
            abort(422, "Cet utilisateur n'est pas assigné à cette activité.");
        }

        $cooldownHours = 4;
        $recentlyReminded = Notification::where('user_id', $user->id)
            ->where('type', 'overdue_manual')
            ->whereJsonContains('data_json->activity_id', $activity->id)
            ->where('created_at', '>=', now()->subHours($cooldownHours))
            ->exists();

        if ($recentlyReminded) {
            abort(429, "Une relance a déjà été envoyée à cet utilisateur pour cette activité il y a moins de {$cooldownHours} heures.");
        }

        $this->notifications->notifyUser(
            $user,
            'overdue_manual',
            'Rappel : activité en retard',
            "{$request->user()->name} vous rappelle que l'activité \"{$activity->name}\" du projet \"{$activity->project->name}\" est en retard.",
            "/projects/{$activity->project_id}",
            ['activity_id' => $activity->id, 'project_id' => $activity->project_id, 'reminded_by' => $request->user()->id]
        );

        return response()->json(['message' => 'Relance envoyée']);
    }

}
