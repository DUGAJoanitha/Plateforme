<?php

namespace App\Http\Controllers\Api;

use App\Concerns\AuthorizesOrganisation;
use App\Jobs\BlurSubmissionFacesJob;
use App\Jobs\EstimateSubmissionHeadcountJob;
use App\Jobs\ValidateFieldSubmissionEvidenceJob;
use App\Models\Activity;
use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\Project;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FieldController extends \App\Http\Controllers\Controller
{
    use AuthorizesOrganisation;

    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /**
     * Get all field forms for a project. A field_agent only ever sees forms
     * tied to one of their own assigned activities (a form created for
     * someone else's activity never appears in their list) — managers see
     * every form, for the "gestion des formulaires terrain" screen.
     * ?activity_id= narrows further to one specific activity (used by the
     * "remplir un formulaire" flow, once the agent has picked which of
     * their activities this collection is for).
     */
    public function listForms(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', [FieldForm::class, $project]);

        $query = $project->fieldForms()
            ->with(['activity:id,name', 'submissions' => function ($query) {
                $query->latest()->limit(5);
            }]);

        if ($request->user()->role === 'field_agent') {
            $query->whereHas('activity', fn ($q) => $q->where(function ($q2) use ($request) {
                $q2->where('responsible_id', $request->user()->id)
                    ->orWhereHas('assignees', fn ($q3) => $q3->where('users.id', $request->user()->id));
            }));
        }

        if ($request->filled('activity_id')) {
            $query->where('activity_id', $request->integer('activity_id'));
        }

        $forms = $query->get();

        // Lets the agent-side UI grey out / label a form it can no longer
        // submit, instead of only finding out after filling the whole thing
        // in (see agentAlreadySubmitted()) — field_agent only, a manager has
        // no "have I submitted this" concept.
        if ($request->user()->role === 'field_agent') {
            $forms->each(fn (FieldForm $form) => $form->already_submitted_by_me = $this->agentAlreadySubmitted($form, $request->user()->id));
        }

        return response()->json([
            'data' => $forms,
        ]);
    }

    /**
     * Create a new field form (JSON Schema) — always scoped to one activity,
     * chosen from activities already assigned to a field agent. That link is
     * what keeps the form out of every other agent's list (see listForms()).
     */
    public function storeForm(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('create', [FieldForm::class, $project]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'activity_id' => ['required', Rule::exists('activities', 'id')->where('project_id', $project->id)],
            'schema_json' => 'required|json',
            // Optional link: when set, every validated submission of this form
            // auto-generates a measure on the linked KPI (see validateSubmission()).
            'kpi_id' => 'nullable|exists:kpis,id',
            'kpi_value_field' => 'nullable|required_with:kpi_id|string|max:255',
            'requires_photo' => 'boolean',
            'requires_gps' => 'boolean',
            'requires_signature' => 'boolean',
        ]);

        // The client sends schema_json as an already-JSON.stringify()'d
        // string (validated above by the 'json' rule, which only checks it
        // parses — it doesn't decode it). FieldForm::schema_json carries a
        // 'json' Eloquent cast, which re-encodes on save — assigning the raw
        // string here would encode it a second time, so every read back
        // decodes to a STRING (the original JSON text) instead of an array,
        // silently discarding every field on both web and mobile. Decoding
        // it here hands the cast a real array, so it's encoded exactly once.
        $validated['schema_json'] = json_decode($validated['schema_json'], true);

        $form = $project->fieldForms()->create($validated)->refresh();

        return response()->json([
            'message' => 'Field form created successfully',
            'data' => $form->load('activity:id,name'),
        ], 201);
    }

    /**
     * Edit an existing field form — most notably schema_json, which is the
     * only way to add/remove fields after creation (there was previously no
     * such route: a coordinator could only build the field list once, at
     * creation time, with no way back in to add a forgotten field). Bumps
     * `version` so a field_agent mid-collection can tell the form changed
     * under them.
     */
    public function updateForm(Request $request, Project $project, FieldForm $form): JsonResponse
    {
        $this->authorizeProject($project);
        abort_if($form->project_id !== $project->id, 404);
        $this->authorize('update', $form);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'activity_id' => ['sometimes', 'required', Rule::exists('activities', 'id')->where('project_id', $project->id)],
            'schema_json' => 'sometimes|required|json',
            'kpi_id' => 'nullable|exists:kpis,id',
            'kpi_value_field' => 'nullable|required_with:kpi_id|string|max:255',
            'requires_photo' => 'boolean',
            'requires_gps' => 'boolean',
            'requires_signature' => 'boolean',
        ]);

        if (isset($validated['schema_json'])) {
            // Same double-encoding trap as storeForm() — decode once here so
            // the model's 'json' cast only encodes it once on save.
            $validated['schema_json'] = json_decode($validated['schema_json'], true);
            $validated['version'] = $form->version + 1;
        }

        $form->update($validated);

        return response()->json([
            'message' => 'Field form updated successfully',
            'data' => $form->fresh()->load('activity:id,name'),
        ]);
    }

    /**
     * Get form details
     */
    public function showForm(Project $project, FieldForm $form): JsonResponse
    {
        $this->authorizeProject($project);
        if ($form->project_id !== $project->id) abort(404);
        $this->authorize('view', $form);

        return response()->json([
            'data' => $form->load('activity:id,name'),
        ]);
    }

    /**
     * Submit field data (can be offline)
     */
    public function submitData(Request $request, Project $project, FieldForm $form): JsonResponse
    {
        $this->authorizeProject($project);
        if ($form->project_id !== $project->id) abort(404);
        $this->authorize('submitData', $form);

        $user = $request->user();

        $validated = $request->validate([
            'data_json' => 'required|json',
            'gps_lat' => 'nullable|numeric|between:-90,90',
            'gps_lng' => 'nullable|numeric|between:-180,180',
            'captured_at' => 'nullable|date',
            'photos' => 'nullable|array',
            // Plan §8.1 — pdf ajouté aux formats acceptés (upload de document
            // sur mobile) ; aucun format existant n'est retiré.
            'photos.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:10240',
            'signature' => 'nullable|file|mimes:jpg,jpeg,png|max:2048',
            'activity_id' => 'nullable|exists:activities,id',
        ]);

        if (!empty($validated['activity_id'])) {
            $activity = Activity::find($validated['activity_id']);
            // Mirrors MyWorkController::tasks() — an activity can be "assigned"
            // to an agent either as the sole responsible_id or via the
            // activity_user pivot (multi-assignee). Checking responsible_id
            // alone would 403 an agent the app itself shows this activity to.
            $isAssigned = $activity && (
                $activity->responsible_id === $user->id
                || $activity->assignees()->where('users.id', $user->id)->exists()
            );
            if (!$isAssigned) {
                abort(403, 'This activity is not assigned to you');
            }
        }

        if ($form->requires_photo && !$request->hasFile('photos')) {
            abort(422, 'This form requires at least one photo.');
        }
        if ($form->requires_gps && (!isset($validated['gps_lat']) || !isset($validated['gps_lng']))) {
            abort(422, 'This form requires a GPS position.');
        }
        if ($form->requires_signature && !$request->hasFile('signature')) {
            abort(422, 'This form requires a signature.');
        }
        if ($this->agentAlreadySubmitted($form, $user->id)) {
            abort(422, 'Vous avez déjà soumis ce formulaire.');
        }

        $photosJson = null;
        $photoHashes = null;
        if ($request->hasFile('photos')) {
            $photoPaths = [];
            $hashes = [];
            foreach ($request->file('photos') as $photo) {
                $hashes[] = hash_file('sha256', $photo->getRealPath());
                $path = $photo->store('field-submissions', 'public');
                $photoPaths[] = $path;
            }
            $photosJson = json_encode($photoPaths);
            $photoHashes = $hashes;
        }

        $signatureUrl = null;
        $signatureHash = null;
        if ($request->hasFile('signature')) {
            $signatureFile = $request->file('signature');
            // Hashed BEFORE store() — proves, from this moment on, exactly
            // which bytes the agent signed (see
            // FieldSubmission::verifySignatureIntegrity()).
            $signatureHash = hash_file('sha256', $signatureFile->getRealPath());
            $signatureUrl = $signatureFile->store('field-signatures', 'public');
        }

        $submission = $form->submissions()->create([
            'agent_id' => $user->id,
            'activity_id' => $validated['activity_id'] ?? null,
            'data_json' => $validated['data_json'],
            'gps_lat' => $validated['gps_lat'] ?? null,
            'gps_lng' => $validated['gps_lng'] ?? null,
            'captured_at' => $validated['captured_at'] ?? now(),
            'photos_json' => $photosJson,
            'photo_hashes' => $photoHashes,
            'signature_url' => $signatureUrl,
            'signature_hash' => $signatureHash,
            'status' => 'pending',
            // Reaching this line means the submission reached the server —
            // that's what "synced" means. Was left null here, so
            // DashboardController's pending_upload count (whereNull
            // synced_at) counted every submission an agent had EVER made,
            // forever, including ones long since validated — the mobile
            // sync widget never went back down no matter how much actually
            // synced, because this, the only endpoint the app really
            // submits through, never marked anything as synced.
            'synced_at' => now(),
        ])->refresh();

        // Closing the linked activity out happens once the anti-fraud check
        // has actually run, not here — see ValidateFieldSubmissionEvidenceJob.
        // At this point the submission could still turn out flagged_fraud,
        // and a flagged submission must stay "en attente de vérification",
        // which wouldn't make sense on an activity already marked completed.
        ValidateFieldSubmissionEvidenceJob::dispatch($submission->id);
        // A4 — comptage indicatif de personnes sur la photo, jamais bloquant.
        EstimateSubmissionHeadcountJob::dispatch($submission->id);

        return response()->json([
            'message' => 'Data submitted successfully',
            'submission_id' => $submission->id,
            'data' => $submission,
        ], 201);
    }

    /**
     * A form always belongs to one specific activity once created through
     * the normal flow (storeForm() requires activity_id) — that makes each
     * one a single, one-time data-collection event, so an agent shouldn't
     * be able to fill and submit it again once they already have. A pending
     * REJECTED submission doesn't count: the agent needs to redo the work
     * and resubmit. Forms without an activity_id are an older/legacy shape
     * (created directly in tests, not reachable through storeForm()) where
     * repeat submissions are a deliberate, still-valid pattern (e.g.
     * recurring KPI counts) — never gated here.
     */
    private function agentAlreadySubmitted(FieldForm $form, int $agentId): bool
    {
        if ($form->activity_id === null) {
            return false;
        }

        return $form->submissions()
            ->where('agent_id', $agentId)
            ->whereIn('status', ['pending', 'synced', 'validated', 'flagged_fraud'])
            ->exists();
    }

    /**
     * Get submissions for a form
     */
    public function getSubmissions(Request $request, Project $project, FieldForm $form): JsonResponse
    {
        $this->authorizeProject($project);
        if ($form->project_id !== $project->id) abort(404);
        $this->authorize('viewAny', [FieldSubmission::class, $project]);

        $query = $form->submissions();

        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        // field_agent only ever sees their own submissions — server-enforced,
        // not an optional client filter (a field_agent-supplied agent_id is ignored).
        if ($request->user()->role === 'field_agent') {
            $query->where('agent_id', $request->user()->id);
        } elseif ($request->has('agent_id')) {
            $query->where('agent_id', $request->agent_id);
        }

        $submissions = $query
            ->with(['agent:id,name', 'activity:id,name'])
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        // This list only ever renders agent/activity/status/date per row
        // (Frontend/app/pages/field/index.vue) — the full record, including
        // the raw form-answer payload and the disk-hash-verified signature
        // flag, is fetched separately via showSubmission() when a row is
        // opened. Dropping them here avoids shipping potentially large
        // data_json/photos_json blobs, and skips a synchronous sha256 file
        // read per row, on every list page load.
        $submissions->getCollection()->transform(
            fn (FieldSubmission $s) => $s->setAppends([])->makeHidden(['data_json', 'photos_json', 'photo_hashes', 'ai_flags'])
        );

        return response()->json([
            'data' => $submissions,
        ]);
    }

    /**
     * Project-wide submissions listing, across every form — distinct from
     * getSubmissions() (form-scoped, field_agent-visible). Backs the
     * flagged-submissions review screen (Frontend/app/pages/field/
     * review.vue): coordinator/se_manager/super_admin only, never
     * field_agent, regardless of the ?status filter used.
     */
    public function listSubmissions(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewFlagged', [FieldSubmission::class, $project]);

        $formIds = FieldForm::where('project_id', $project->id)->pluck('id');

        $query = FieldSubmission::whereIn('form_id', $formIds)
            ->with(['agent', 'activity', 'form', 'fraudCheckResults']);

        // Accepts a single status or a comma-separated list — the "Soumissions
        // à revoir" screen (Frontend/app/pages/field/review.vue) passes
        // "flagged_fraud,rejected,pending" so a coordinator sees one unified
        // queue of everything needing attention: open fraud flags, rejections
        // still awaiting the agent's correction, and their resubmissions
        // (which land back here as a fresh 'pending' row) — not just fraud
        // flags as before.
        if ($request->filled('status')) {
            $query->whereIn('status', explode(',', $request->string('status')));
        }

        $submissions = $query->orderBy('created_at', 'desc')->paginate(20);

        // Unlike getSubmissions() above, this list (field/review.vue) DOES
        // render photo_urls/signature_display_url/signature_verified inline
        // per row — no separate detail fetch happens for a flagged
        // submission, so those appends must stay. Only the raw form-answer
        // payload (never rendered on this screen) is dropped.
        $submissions->getCollection()->transform(fn (FieldSubmission $s) => $s->makeHidden(['data_json']));

        return response()->json([
            'data' => $submissions,
        ]);
    }

    /**
     * Full detail of a single submission — answers, photo URLs, GPS,
     * signature — so a reviewer can actually inspect the evidence before
     * validating/rejecting instead of acting blind from the list row. Same
     * access as listSubmissions() (coordinator/se_manager/super_admin);
     * field_agent has no reason to reach this (their own submission list
     * already carries everything the agent-side UI needs).
     */
    public function showSubmission(Project $project, FieldSubmission $submission): JsonResponse
    {
        $this->authorizeProject($project);
        if ($submission->form->project_id !== $project->id) abort(404);
        $this->authorize('view', $submission);

        return response()->json([
            'data' => $submission->load(['form', 'agent', 'activity', 'fraudCheckResults']),
        ]);
    }

    /**
     * Validate a field submission
     */
    public function validateSubmission(Request $request, Project $project, FieldSubmission $submission): JsonResponse
    {
        $this->authorizeProject($project);
        if ($submission->form->project_id !== $project->id) abort(404);

        // Authorization check
        if (!$request->user()->can('validate_data')) {
            abort(403, 'You cannot validate submissions');
        }

        if ($submission->status === 'flagged_fraud') {
            abort(422, 'Suspicion de fraude détectée — vérification requise.');
        }

        $submission->validate();
        $this->recordKpiMeasureFromSubmission($submission, $project);
        // Module 4 (RGPD) — le comptage vient d'être validé par un humain :
        // les photos entrent dans le stockage définitif, donc les visages
        // sont anonymisés maintenant (voir BlurSubmissionFacesJob, qui
        // explique pourquoi pas plus tôt).
        BlurSubmissionFacesJob::dispatch($submission->id);
        // Plan §G — the only path that actually closes the linked activity
        // out: the anti-fraud job/clearFlag only ever get it as far as
        // 'awaiting_validation' now (see FieldSubmission::
        // markLinkedActivityAwaitingValidation()).
        $submission->completeLinkedActivity();

        return response()->json([
            'message' => 'Submission validated successfully',
            'data' => $submission,
        ]);
    }

    /**
     * When the submission's form is linked to a KPI (FieldForm::kpi_id), pull
     * the numeric value out of data_json at the configured key
     * (FieldForm::kpi_value_field) and record it as a measure — no manual
     * step required. Silently does nothing if the form isn't linked, or if
     * the configured key is missing/non-numeric (malformed data shouldn't
     * corrupt the KPI's history).
     */
    private function recordKpiMeasureFromSubmission(FieldSubmission $submission, Project $project): void
    {
        $form = $submission->form;
        if (!$form->kpi_id || !$form->kpi_value_field) {
            return;
        }

        // data_json is occasionally stored double-JSON-encoded (a pre-existing
        // quirk of how submitData()/syncBatch() persist it as a raw string) —
        // decode defensively so extraction works regardless.
        $data = $submission->data_json;
        if (is_string($data)) {
            $data = json_decode($data, true) ?? [];
        }

        $value = data_get($data, $form->kpi_value_field);
        if (!is_numeric($value)) {
            return;
        }

        $kpi = $form->kpi;

        // A financial/activity KPI's value comes exclusively from Finance/
        // activity data (see KPI::syncFromBudget()/syncFromActivities()) — a
        // field submission should never feed one, even if a form were
        // mistakenly linked to one.
        if (in_array($kpi->type, ['financial', 'activity'], true)) {
            return;
        }

        $wasOnTrack = $kpi->isOnTrack();

        $kpi->measures()->create([
            'value' => (float) $value,
            'source' => 'field_collection',
            'collected_at' => now(),
            'collected_by' => $submission->agent_id,
            'notes' => "Généré automatiquement depuis la soumission terrain #{$submission->id}.",
        ]);

        // Cumulative: this submission is an increment (e.g. "42 more people
        // trained"), current_value is the sum of every measure ever recorded
        // (see KPI::recalculateCurrentValueFromMeasures()).
        $kpi->recalculateCurrentValueFromMeasures();

        if (!$wasOnTrack && $kpi->isOnTrack()) {
            $this->notifications->notifyOrgRoles(
                $project,
                ['coordinator', 'se_manager'],
                'kpi_milestone',
                'Objectif KPI atteint',
                "Le KPI \"{$kpi->name}\" du projet \"{$project->name}\" a atteint son objectif ({$kpi->current_value}/{$kpi->target_value} {$kpi->unit}) via une collecte terrain.",
                "/kpis?project={$project->id}&kpi={$kpi->id}",
                ['kpi_id' => $kpi->id, 'project_id' => $project->id]
            );
        }
    }

    /**
     * Reject a field submission
     */
    public function rejectSubmission(Request $request, Project $project, FieldSubmission $submission): JsonResponse
    {
        $this->authorizeProject($project);
        if ($submission->form->project_id !== $project->id) abort(404);
        $this->authorize('reject', $submission);

        $validated = $request->validate([
            'reason' => 'required|string',
        ]);

        $submission->update([
            'status' => 'rejected',
            'validation_notes' => $validated['reason'],
        ]);

        // Plan §G — bounce the linked activity back to work-in-progress: a
        // rejection means the evidence wasn't good enough, so 'awaiting_
        // validation' can't stand (only ever set there by the agent's own
        // submission, never touched otherwise). Never touches a
        // 'completed'/'cancelled' activity — a rejection reaching this late
        // (e.g. re-review after another submission already closed it) must
        // not reopen a decision already made through a different submission.
        $activityId = $submission->form?->activity_id;
        if ($activityId !== null) {
            $activity = Activity::find($activityId);
            if ($activity && $activity->status === 'awaiting_validation') {
                $activity->update(['status' => 'in_progress']);
            }
        }

        // The agent previously had no way to learn a submission was rejected
        // short of manually reopening the form — agentAlreadySubmitted()
        // already excludes 'rejected' from its status check, so resubmission
        // was always technically possible, it just went unannounced.
        $submission->loadMissing('agent', 'form.project');
        if ($submission->agent) {
            $this->notifications->notifyUser(
                $submission->agent,
                'system_message',
                'Soumission terrain rejetée — correction demandée',
                "Votre soumission pour \"{$submission->form?->name}\" a été rejetée : {$validated['reason']} Merci de corriger et de soumettre à nouveau.",
                "/field?project={$submission->form?->project_id}",
                ['submission_id' => $submission->id, 'project_id' => $submission->form?->project_id]
            );
        }

        return response()->json([
            'message' => 'Submission rejected',
            'data' => $submission,
        ]);
    }

    /**
     * Clear a 'flagged_fraud' submission after human review, sending it back
     * into the normal validation circuit ('pending'). Deliberately narrower
     * than validateSubmission's ability set — a fraud flag can only be lifted
     * by coordinator/se_manager, never a bare 'validate_data' holder acting
     * automatically, and requires a written justification for the audit trail.
     */
    public function clearFlag(Request $request, Project $project, FieldSubmission $submission): JsonResponse
    {
        $this->authorizeProject($project);
        if ($submission->form->project_id !== $project->id) abort(404);

        if (!in_array($request->user()->role, ['coordinator', 'se_manager'], true)) {
            abort(403, 'Only a coordinator or S&E manager can clear a fraud flag');
        }

        if ($submission->status !== 'flagged_fraud') {
            abort(422, 'This submission is not currently flagged.');
        }

        $validated = $request->validate([
            'justification' => 'required|string|min:10',
        ]);

        $submission->update([
            'status' => 'pending',
            'validation_notes' => "Signalement levé par {$request->user()->name} : {$validated['justification']}",
        ]);

        // The flag turning out to be a false positive is the same outcome
        // as the anti-fraud job passing it cleanly the first time — see
        // FieldSubmission::markLinkedActivityAwaitingValidation(). Still
        // requires the Responsable S&E's explicit validateSubmission() to
        // actually close the activity out.
        $submission->markLinkedActivityAwaitingValidation();

        return response()->json([
            'message' => 'Fraud flag cleared',
            'data' => $submission,
        ]);
    }

    /**
     * Sync batch submissions (offline support)
     * Receives array of submissions to sync
     */
    public function syncBatch(Request $request): JsonResponse
    {
        $user = $request->user();

        // Sync-batch is the offline-first mirror of submitData() — it must be
        // exactly as locked down, not a backdoor around the same rule.
        if ($user->role !== 'field_agent') {
            abort(403, 'Only field agents can sync field submissions');
        }

        $validated = $request->validate([
            'submissions' => 'required|array',
            'submissions.*.form_id' => 'required|exists:field_forms,id',
            'submissions.*.data_json' => 'required|json',
            'submissions.*.gps_lat' => 'nullable|numeric',
            'submissions.*.gps_lng' => 'nullable|numeric',
            'submissions.*.captured_at' => 'nullable|date',
            'submissions.*.activity_id' => 'nullable|exists:activities,id',
        ]);

        $syncedCount = 0;
        $errors = [];

        foreach ($validated['submissions'] as $submissionData) {
            $form = FieldForm::with('project')->find($submissionData['form_id']);

            // Cross-organisation attempt: abort the whole batch rather than
            // silently skipping — this is a security violation, not a data error.
            if (!$form->project || ($form->project->org_id !== $user->org_id && $user->role !== 'super_admin')) {
                abort(403, 'Cross-organisation sync attempt blocked');
            }

            // This endpoint carries no multipart files — a form requiring a
            // photo or signature can never be legitimately completed through
            // it, so silently accepting it would bypass both the field's own
            // configuration and the anti-fraud pipeline below entirely. It
            // must go through submitData() once connectivity allows instead.
            if ($form->requires_photo || $form->requires_signature) {
                $errors[] = [
                    'form_id' => $submissionData['form_id'],
                    'error' => 'This form requires a photo or signature and cannot be synced without them — submit it once online.',
                ];
                continue;
            }
            if ($form->requires_gps && (empty($submissionData['gps_lat']) || empty($submissionData['gps_lng']))) {
                $errors[] = [
                    'form_id' => $submissionData['form_id'],
                    'error' => 'This form requires GPS coordinates.',
                ];
                continue;
            }

            $activityId = $submissionData['activity_id'] ?? null;
            if ($activityId !== null) {
                $activity = Activity::find($activityId);
                $isAssigned = $activity && (
                    $activity->responsible_id === $user->id
                    || $activity->assignees()->where('users.id', $user->id)->exists()
                );
                if (!$isAssigned) {
                    abort(403, 'This activity is not assigned to you');
                }
            }

            if ($this->agentAlreadySubmitted($form, $user->id)) {
                $errors[] = [
                    'form_id' => $submissionData['form_id'],
                    'error' => 'Vous avez déjà soumis ce formulaire.',
                ];
                continue;
            }

            try {
                $submission = $form->submissions()->create([
                    'agent_id' => $user->id,
                    'activity_id' => $activityId,
                    'data_json' => $submissionData['data_json'],
                    'gps_lat' => $submissionData['gps_lat'] ?? null,
                    'gps_lng' => $submissionData['gps_lng'] ?? null,
                    'captured_at' => $submissionData['captured_at'] ?? now(),
                    'status' => 'synced',
                    'synced_at' => now(),
                ]);

                // Same anti-fraud pipeline as submitData() — the GPS-bounds
                // check still applies here even without photos, closing the
                // bypass this endpoint used to leave wide open.
                ValidateFieldSubmissionEvidenceJob::dispatch($submission->id);
                // A4 — no-op today (this endpoint doesn't accept photos_json
                // yet), dispatched for parity if that ever changes.
                EstimateSubmissionHeadcountJob::dispatch($submission->id);

                $syncedCount++;
            } catch (\Exception $e) {
                $errors[] = [
                    'form_id' => $submissionData['form_id'],
                    'error' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'message' => "Synced $syncedCount submissions",
            'synced_count' => $syncedCount,
            'errors' => $errors,
        ]);
    }

    /**
     * Get submission location map data
     */
    public function getLocationData(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);
        $this->authorize('viewAny', [FieldSubmission::class, $project]);

        $user = $request->user();

        $submissions = $project->fieldForms()
            ->with(['submissions.agent:id,name', 'submissions.activity:id,name'])
            ->get()
            ->flatMap(fn($form) => $form->submissions)
            ->filter(fn($s) => $s->gps_lat && $s->gps_lng)
            // field_agent only ever sees their own points on the map.
            ->filter(fn($s) => $user->role !== 'field_agent' || $s->agent_id === $user->id)
            ->map(fn($s) => [
                'id' => $s->id,
                'lat' => $s->gps_lat,
                'lng' => $s->gps_lng,
                'agent' => $s->agent->name,
                'activity' => $s->activity?->name ?? 'N/A',
                'created_at' => $s->created_at,
            ]);

        return response()->json([
            'data' => $submissions,
        ]);
    }

}
