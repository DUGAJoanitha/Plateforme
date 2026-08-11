<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class KPI extends Model
{
    use HasFactory;

    protected $table = 'kpis';

    protected $fillable = [
        'project_id',
        'type',
        'budget_line_id',
        'goal_id',
        'name',
        'target_value',
        'current_value',
        'unit',
        'frequency',
        'baseline',
        'description',
    ];

    protected $casts = [
        'target_value' => 'float',
        'current_value' => 'float',
        'baseline' => 'float',
    ];

    /**
     * Get the project that owns this KPI
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * Only meaningful for a 'financial' KPI — the specific budget line it
     * tracks. Null means it tracks the whole project's aggregate budget
     * instead (see syncFromBudget()).
     */
    public function budgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class, 'budget_line_id');
    }

    /**
     * Only meaningful for an 'activity' KPI — the specific Goal whose
     * activities it tracks. Null means it tracks every activity in the
     * project instead (see syncFromActivities()). Distinct from goals()
     * below (a KPI manually linked to contribute to a Goal's OWN progress
     * average) — this is the reverse direction: the Goal feeding THIS KPI's
     * value, not the other way round.
     */
    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class, 'goal_id');
    }

    /**
     * Get all measurements for this KPI
     */
    public function measures(): HasMany
    {
        return $this->hasMany(KPIMeasure::class, 'kpi_id');
    }

    /**
     * Field forms whose validated submissions auto-generate a measure on this
     * KPI (see FieldController::validateSubmission). Used both for the
     * auto-creation pipeline and to scope a field_agent's read access.
     */
    public function fieldForms(): HasMany
    {
        return $this->hasMany(FieldForm::class, 'kpi_id');
    }

    /**
     * Goals (OKR) this KPI contributes progress toward.
     */
    public function goals(): BelongsToMany
    {
        // Explicit pivot keys: Laravel's default FK inference snake_cases this
        // class's own name, and "KPI" (all-caps) becomes "k_p_i", not "kpi".
        return $this->belongsToMany(Goal::class, 'goal_kpi', 'kpi_id', 'goal_id');
    }

    /**
     * A field_agent may only see this KPI if it is linked (via a FieldForm)
     * to at least one submission made against an activity assigned to them —
     * see KPIPolicy.
     */
    public function isAccessibleToFieldAgent(User $user): bool
    {
        return $this->fieldForms()
            ->whereHas('submissions.activity', fn ($q) => $q->where(function ($q2) use ($user) {
                $q2->where('responsible_id', $user->id)
                    ->orWhereHas('assignees', fn ($q3) => $q3->where('users.id', $user->id));
            }))
            ->exists();
    }

    /**
     * Calculate performance percentage (can exceed 100 if target is surpassed)
     */
    public function calculatePerformance(): float
    {
        if ($this->target_value == 0) {
            return 0;
        }
        
        return ($this->current_value / $this->target_value) * 100;
    }

    /**
         * The bar isn't fixed at 70% — a project already flagged as high-risk
     * (Project::risk_score, the AIService composite 0-100 score) demands
     * more headroom before a KPI counts as healthy: threshold =
     * 70% - (risk_score / 10), clamped to [50%, 70%]. risk_score 0 (or
     * unset) keeps the original 70% bar; risk_score 100 lowers it to 60% —
     * the 50% floor guards against a threshold that would otherwise become
     * meaninglessly low if risk_score ever exceeded its normal 0-100 range.
     *
     * Extracted as a pure static function (rather than inlined in
     * isOnTrack()) so AIService::calculateRiskScore() can apply it to an
     * explicitly-frozen risk_score instead of each KPI re-resolving
     * project.risk_score for itself — see that method's own comment for why.
     */
    public static function onTrackThreshold(float $riskScore): float
    {
        return max(50, min(70, 70 - ($riskScore / 10)));
    }

    /**
     * Check if KPI is on track against the project's current (live)
     * risk_score. Fine for a dashboard read; AIService::calculateRiskScore()
     * deliberately does NOT use this method when it recomputes risk_score
     * itself — see that method's comment.
     */
    public function isOnTrack(): bool
    {
        $riskScore = $this->project?->risk_score ?? 0;

        return $this->calculatePerformance() >= self::onTrackThreshold($riskScore);
    }

    /**
     * Get measurement history
     */
    public function getHistory()
    {
        return $this->measures()
            ->orderBy('collected_at', 'desc')
            ->get();
    }

    /**
     * Recomputes current_value after a new measure is recorded. A 'project'
     * KPI accumulates — each measure is an increment (e.g. "15 more people
     * trained this week", whether typed manually or auto-generated from a
     * validated field submission), so current_value is the running sum of
     * every measure ever recorded, never just the latest one. A 'financial'
     * KPI never takes a measure through this path — its value is a Finance
     * snapshot kept in sync by syncFromBudget() below — guarded here only
     * defensively in case a FieldForm is ever mistakenly linked to one.
     */
    public function recalculateCurrentValueFromMeasures(): void
    {
        if (in_array($this->type, ['financial', 'activity'], true)) {
            return;
        }

        $this->update(['current_value' => (float) $this->measures()->sum('value')]);
    }

    /**
     * Recomputes target_value/current_value/unit for a 'financial' KPI from
     * the real Finance data it tracks — either one specific BudgetLine
     * (allocated vs spent) or, when budget_line_id is null, the whole
     * project's aggregate (budget_total vs the sum spent across all its
     * budget lines). A financial KPI's value is never typed by hand — this
     * is called automatically whenever the underlying budget data changes
     * (see BudgetLine::booted() and Project::booted()), so it can never
     * drift from the real budget the way a manually-copied figure would.
     * Also logs a measure each time, giving a financial KPI the same
     * "Historique" trend chart as any other KPI.
     */
    public function syncFromBudget(): void
    {
        if ($this->type !== 'financial') {
            return;
        }

        if ($this->budget_line_id) {
            $this->loadMissing('budgetLine');
            $allocated = (float) ($this->budgetLine->allocated ?? 0);
            $spent = (float) ($this->budgetLine->spent ?? 0);
        } else {
            $this->loadMissing('project');
            $allocated = (float) ($this->project->budget_total ?? 0);
            $spent = (float) $this->project->budgetLines()->sum('spent');
        }

        if ($allocated === (float) $this->target_value && $spent === (float) $this->current_value) {
            return;
        }

        $this->update(['target_value' => $allocated, 'current_value' => $spent, 'unit' => 'FCFA']);

        $this->measures()->create([
            'value' => $spent,
            'source' => 'budget_sync',
            'collected_at' => now(),
        ]);
    }

    /**
     * Recomputes target_value/current_value for an 'activity' KPI from the
     * real activity data it tracks — either one specific Goal (its
     * activities' total vs completed count) or, when goal_id is null, the
     * whole project's aggregate (every activity across every goal). Mirrors
     * syncFromBudget() exactly: never typed by hand, called automatically
     * whenever the underlying activity data changes (see
     * Activity::booted()), and logs a measure each time for the same
     * "Historique" trend chart every other KPI gets.
     */
    public function syncFromActivities(): void
    {
        if ($this->type !== 'activity') {
            return;
        }

        if ($this->goal_id) {
            $activities = Activity::where('goal_id', $this->goal_id);
        } else {
            $activities = Activity::where('project_id', $this->project_id);
        }

        $total = (float) $activities->count();
        $completed = (float) (clone $activities)->where('status', 'completed')->count();

        if ($total === (float) $this->target_value && $completed === (float) $this->current_value) {
            return;
        }

        $this->update(['target_value' => $total, 'current_value' => $completed, 'unit' => 'activités']);

        $this->measures()->create([
            'value' => $completed,
            'source' => 'activity_sync',
            'collected_at' => now(),
        ]);
    }
}
