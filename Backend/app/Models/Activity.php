<?php

namespace App\Models;

use App\Events\ActivityProgressUpdated;
use App\Events\ActivityStatusChanged;
use App\Services\AIService;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Activity extends Model
{
    use HasFactory;

    protected $table = 'activities';

    protected $fillable = [
        'project_id',
        'goal_id',
        // Plan §F — budget prévu et indicateur liés (additifs, nullable) :
        // voir budgetLine()/kpi() ci-dessous.
        'budget_line_id',
        'kpi_id',
        'name',
        'responsible_id',
        'start_date',
        'end_date',
        'status',
        'progress',
        'progress_before_completion',
        'depends_on',
        'description',
    ];

    protected $casts = [
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'progress' => 'integer',
    ];

    /**
     * Transient (never persisted) — set by ActivityController::block() just
     * before saving so the updated() hook below can fold the human-entered
     * reason into the notifications it fires for this same save, without
     * a dedicated column or a second, duplicate notification call.
     */
    public ?string $blockingReasonForNotification = null;

    /**
     * Get the project that owns this activity. Kept as a real column
     * (denormalized) for the many existing queries built directly around
     * it — but it's no longer an independent entry point: goal_id is the
     * real, mandatory parent (see goal() below), and project_id is always
     * derived FROM the goal at creation (ActivityController::store()),
     * never accepted on its own.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * The Objectif this activity belongs to — mandatory (cahier des
     * charges hierarchy: Programme → Projet → Objectif → Activité). An
     * activity is never attached to a Project without going through one.
     */
    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class, 'goal_id');
    }

    /**
     * Get the responsible user
     */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    /**
     * Plan §F — budget prévu de l'activité : distinct de expenses.activity_id
     * (qui suit les dépenses RÉELLES). Nullable, purement indicatif.
     */
    public function budgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class, 'budget_line_id');
    }

    /**
     * Plan §F — indicateur explicitement choisi pour cette activité, en
     * complément (jamais en remplacement) du KPI 'activity' auto-créé par
     * Activity::booted() ci-dessous.
     */
    public function kpi(): BelongsTo
    {
        return $this->belongsTo(KPI::class, 'kpi_id');
    }

    /**
     * Get all evidence for this activity
     */
    public function evidences(): HasMany
    {
        return $this->hasMany(FieldSubmission::class, 'activity_id');
    }

    /**
     * Get all discussion comments for this activity
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class, 'activity_id');
    }

    /**
     * Pièces jointes (cahier des charges 5.13 "Partage fichiers").
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(ActivityAttachment::class, 'activity_id')->orderByDesc('created_at');
    }

    /**
     * Multiple assignees (layered on top of the single responsible_id, which
     * stays the primary owner for notifications) — the original TaskAssignee
     * intent, editable from the project page's Objectifs & Activités tab.
     */
    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'activity_user');
    }

    /**
     * Audit trail of progress changes (who/when/old→new).
     */
    public function progressHistories(): HasMany
    {
        return $this->hasMany(ActivityProgressHistory::class, 'activity_id')->orderByDesc('changed_at');
    }

    /**
     * AI-generated narrative progress reports, on demand — see
     * AIService::generateActivityReport(). Every generation is history, never
     * overwritten.
     */
    public function reports(): HasMany
    {
        return $this->hasMany(ActivityReport::class)->orderByDesc('generated_at');
    }

    /**
     * The specific unfinished Activity this one depends on, when it's the
     * reason this activity is blocked — null once that dependency is
     * completed (or if there's no dependency at all). Named/typed
     * separately from isBlocked() below so a caller that needs to build a
     * clear rejection message ("blocked by X") doesn't have to re-run the
     * same lookup a second time.
     */
    public function blockingDependency(): ?self
    {
        if (!$this->depends_on) {
            return null;
        }

        $dependency = self::find($this->depends_on);

        return ($dependency && $dependency->status !== 'completed') ? $dependency : null;
    }

    /**
     * Check if activity is blocked by dependencies
     */
    public function isBlocked(): bool
    {
        return $this->blockingDependency() !== null;
    }

    /**
     * Mark activity as completed
     */
    public function markComplete(): void
    {
        $this->update([
            'status' => 'completed',
            'progress' => 100,
        ]);
    }

    /**
     * Plan §G — statut intermédiaire entre soumission terrain et clôture
     * effective : jamais posé sur une activité déjà 'completed'/'cancelled'
     * (une soumission tardive ou un flag levé après coup ne doit pas rouvrir
     * ce qui est déjà tranché).
     */
    public function markAwaitingValidation(): void
    {
        if (in_array($this->status, ['completed', 'cancelled'], true)) {
            return;
        }

        $this->update(['status' => 'awaiting_validation']);
    }

    /**
     * An activity is delayed once its end_date has passed without being completed/cancelled.
     * Referenced by AIService and ReportController for risk scoring and report stats.
     */
    public function isDelayed(): bool
    {
        if (in_array($this->status, ['completed', 'cancelled'], true)) {
            return false;
        }

        return $this->end_date !== null && $this->end_date->isPast();
    }

    protected static function booted(): void
    {
        // Cahier des charges hierarchy: Programme → Projet → Objectif →
        // Activité — an activity is never attached to a Project without
        // going through a Goal. ActivityController::store() already
        // validates goal_id as required before this is ever reached; this
        // is the uniform, driver-agnostic backstop (the DB-level NOT NULL
        // constraint only applies on Postgres — SQLite, the test suite's
        // driver, can't ALTER COLUMN to add it — see the migration that
        // introduced goal_id) for any OTHER path that creates an Activity
        // directly (seeders, tinker, a future endpoint that forgets to ask).
        static::creating(function (Activity $activity) {
            if (!$activity->goal_id) {
                throw new \InvalidArgumentException(
                    'Une activité doit obligatoirement être rattachée à un objectif (goal_id).'
                );
            }
        });

        // Same pattern as Risk's status-change logging: read in updated()
        // (not saved()) because Eloquent only refreshes $original after all
        // save-related events fire — getOriginal('progress') here still
        // reliably returns the pre-update value.
        static::updated(function (Activity $activity) {
            if ($activity->wasChanged('progress')) {
                $activity->progressHistories()->create([
                    'previous_progress' => $activity->getOriginal('progress'),
                    'new_progress' => $activity->progress,
                    'changed_by' => auth()->id(),
                    'changed_at' => now(),
                ]);
            }

            // "activity_update" notifications: existing assignees/responsible
            // learn about a status change, or a significant (≥20pt) progress
            // jump, that ISN'T a (re)assignment — that case is already
            // covered separately by ActivityController::notifyAssignment().
            // Small progress ticks are deliberately excluded to avoid
            // spamming assignees on every single edit.
            $statusChanged = $activity->wasChanged('status');
            $significantProgressJump = $activity->wasChanged('progress')
                && abs($activity->progress - $activity->getOriginal('progress')) >= 20;

            if ($statusChanged || $significantProgressJump) {
                $activity->notifyUpdateToAssignees();
            }

            // Plan §4.3 — live push (Reverb), independent of the in-app
            // Notification rows above: a Gantt/activity list open on
            // another screen updates immediately, not just on next reload.
            // Every progress/status write goes through this one hook
            // (update(), updateProgress(), toggleCompletion(), complete(),
            // block(), unblock() all funnel through Eloquent's save()), so
            // dispatching here covers every call site at once instead of
            // repeating it at each controller action. try/catch mirrors
            // NotificationService::notifyUser() exactly: a broadcast-server
            // hiccup (Reverb not running, misconfigured, momentarily down)
            // must never fail the save that triggered it.
            try {
                if ($activity->wasChanged('progress') || $statusChanged) {
                    event(new ActivityProgressUpdated($activity));
                }
                if ($statusChanged) {
                    event(new ActivityStatusChanged($activity, $activity->getOriginal('status')));
                }
            } catch (\Throwable $e) {
                report($e);
            }

            // Automatic closure report: fires once, the moment status
            // actually becomes 'completed' (never on a plain re-save with an
            // already-completed status).
            if ($statusChanged && $activity->status === 'completed') {
                $activity->generateClosureReport();
                $activity->notifyManagersOfCompletion();
            } elseif ($statusChanged) {
                // Every OTHER status transition (pending/in_progress/blocked/
                // cancelled) also needs to reach the responsable S&E — not
                // just completion — so their dashboard's alerts genuinely
                // reflect how an activity is evolving, not only when it's done.
                $activity->notifyManagersOfStatusChange();
            }
        });

        // Whenever an activity is created, its status changes, or it moves
        // to a different goal, ensure the project's one aggregated 'activity'
        // KPI exists — fully automatic, no manual creation form, no
        // suggestion to accept: the first activity ever created in a project
        // is what brings its KPI into existence — then resync every
        // 'activity' KPI that depends on it: the aggregate (goal_id null)
        // whose count shifts whenever any of the project's activities
        // change, or (if one was ever created directly, e.g. via the API/
        // tests) one tracking this exact goal. Mirrors BudgetLine::booted()'s
        // saved() hook exactly (see KPI::syncFromActivities()).
        static::saved(function (Activity $activity) {
            KPI::firstOrCreate(
                ['project_id' => $activity->project_id, 'type' => 'activity', 'goal_id' => null],
                ['name' => 'Activités réalisées', 'unit' => 'activités', 'frequency' => 'monthly', 'target_value' => 0, 'current_value' => 0]
            );

            KPI::where('type', 'activity')
                ->where(function ($query) use ($activity) {
                    $query->where('goal_id', $activity->goal_id)
                        ->orWhere(function ($query2) use ($activity) {
                            $query2->whereNull('goal_id')->where('project_id', $activity->project_id);
                        });
                })
                ->get()
                ->each(fn (KPI $kpi) => $kpi->syncFromActivities());
        });
    }

    /**
     * "Mon travail" lets an assignee mark their own task done without ever
     * opening the project page — the SE-manager still needs to know, so this
     * fires a dedicated 'activity_completed' alert to every se_manager in the
     * project's organisation. Distinct from notifyUpdateToAssignees() above:
     * different audience (managers, not co-assignees) and narrower trigger
     * (completion only, not every status/progress change).
     */
    private function notifyManagersOfCompletion(): void
    {
        $this->loadMissing('project');
        if (!$this->project) {
            return;
        }

        app(NotificationService::class)->notifyOrgRoles(
            $this->project,
            ['se_manager'],
            'activity_completed',
            'Activité terminée',
            "L'activité \"{$this->name}\" du projet \"{$this->project->name}\" a été marquée comme terminée.",
            "/projects/{$this->project_id}",
            ['activity_id' => $this->id, 'project_id' => $this->project_id]
        );
    }

    /**
     * Every status change OTHER than completion (see notifyManagersOfCompletion
     * above for that one) still needs to reach the responsable S&E — an
     * activity going pending/in_progress/blocked/cancelled is exactly the
     * kind of evolution their dashboard and alerts exist to surface. Reuses
     * the existing 'activity_update' type (same one assignees get) rather
     * than adding a new enum value for what's really the same event, just a
     * different audience.
     */
    private function notifyManagersOfStatusChange(): void
    {
        $this->loadMissing('project');
        if (!$this->project) {
            return;
        }

        $labels = [
            'pending' => 'remise en attente',
            'in_progress' => 'en cours',
            'blocked' => 'bloquée',
            'cancelled' => 'annulée',
        ];
        $label = $labels[$this->status] ?? $this->status;
        $reasonSuffix = $this->status === 'blocked' && $this->blockingReasonForNotification
            ? " Motif : {$this->blockingReasonForNotification}."
            : '';

        app(NotificationService::class)->notifyOrgRoles(
            $this->project,
            ['se_manager'],
            'activity_update',
            'Statut d\'activité mis à jour',
            "L'activité \"{$this->name}\" du projet \"{$this->project->name}\" est maintenant {$label}.{$reasonSuffix}",
            "/projects/{$this->project_id}",
            ['activity_id' => $this->id, 'project_id' => $this->project_id]
        );
    }

    /**
     * "One active closure report per activity" — updateOrCreate() means a
     * completed → in_progress → completed round-trip regenerates the same
     * row (fresh content/generated_at) instead of piling up duplicates.
     * manual_notes is deliberately left out of the update payload so
     * observations added after the first closure survive a later
     * regeneration; type/content/generated_at are what's expected to shift.
     */
    private function generateClosureReport(): void
    {
        $content = app(AIService::class)->generateActivityReport($this);

        $this->reports()->updateOrCreate(
            ['type' => 'closure'],
            [
                'content' => $content,
                'generated_at' => now(),
                'generated_by' => auth()->id(),
            ]
        );
    }

    private function notifyUpdateToAssignees(): void
    {
        $recipientIds = $this->assignees()->pluck('users.id')
            ->push($this->responsible_id)
            ->filter()
            ->unique()
            ->reject(fn ($id) => $id === auth()->id());

        if ($recipientIds->isEmpty()) {
            return;
        }

        $notifications = app(NotificationService::class);
        $reasonSuffix = $this->status === 'blocked' && $this->blockingReasonForNotification
            ? " Motif : {$this->blockingReasonForNotification}."
            : '';

        foreach (User::whereIn('id', $recipientIds)->get() as $user) {
            $notifications->notifyUser(
                $user,
                'activity_update',
                'Activité mise à jour',
                "L'activité \"{$this->name}\" a été mise à jour (statut : {$this->status}, avancement : {$this->progress}%).{$reasonSuffix}",
                "/projects/{$this->project_id}",
                ['activity_id' => $this->id, 'project_id' => $this->project_id]
            );
        }
    }
}
