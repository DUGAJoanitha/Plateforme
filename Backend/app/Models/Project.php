<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'projects';

    protected $fillable = [
        'name',
        'org_id',
        'programme_id',
        'project_type',
        'budget_total',
        'start_date',
        'end_date',
        'status',
        'risk_score',
        'description',
        'custom_fields',
        'reference_lat_min',
        'reference_lat_max',
        'reference_lng_min',
        'reference_lng_max',
        // Plan §1.5 — bailleur & zone géographique (nullable, additif).
        'funder_name',
        'geographic_zone',
        // Plan §B.7 — devise de référence (défaut 'XOF', voir migration).
        'reference_currency',
    ];

    protected $casts = [
        'budget_total' => 'decimal:2',
        'risk_score' => 'float',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'custom_fields' => 'json',
        'reference_lat_min' => 'float',
        'reference_lat_max' => 'float',
        'reference_lng_min' => 'float',
        'reference_lng_max' => 'float',
    ];

    /**
     * budget_total feeds project-wide financial KPIs (budget_line_id null —
     * see KPI::syncFromBudget()) — resync them whenever it's edited, the
     * same way BudgetLine::booted() resyncs on allocated/spent changes.
     */
    protected static function booted(): void
    {
        static::saved(function (Project $project) {
            if (! $project->wasChanged('budget_total') || (float) $project->budget_total <= 0) {
                return;
            }

            KPI::firstOrCreate(
                ['project_id' => $project->id, 'type' => 'financial', 'budget_line_id' => null],
                ['name' => 'Budget consommé', 'unit' => 'FCFA', 'frequency' => 'monthly', 'target_value' => 0, 'current_value' => 0]
            );

            $project->kpis()
                ->where('type', 'financial')
                ->whereNull('budget_line_id')
                ->get()
                ->each(fn (KPI $kpi) => $kpi->syncFromBudget());

            // The envelope set here must actually show up as spendable money
            // in Finance, not just as this KPI's target — a coordinator who
            // enters 12M FCFA at project creation and then sees 0 FCFA on
            // the Finance page (nothing to allocate expenses against yet)
            // reasonably reads that as the number having gone nowhere.
            // Seeding one catch-all line lets it be used immediately; it's
            // an ordinary BudgetLine afterward — rename it, or split it into
            // finer categories via the existing reallocation flow. Only
            // fires while the project genuinely has no line yet: once the
            // coordinator has started managing lines (even just this one),
            // further edits to budget_total must never silently rewrite
            // what they've since built on top of it.
            if ($project->budgetLines()->count() === 0) {
                $project->budgetLines()->create([
                    'category' => 'Budget général',
                    'allocated' => $project->budget_total,
                ]);
            }
        });
    }

    /**
     * Get the organisation that owns this project
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class, 'org_id');
    }

    /**
     * Get the programme this project belongs to
     */
    public function programme(): BelongsTo
    {
        return $this->belongsTo(Programme::class, 'programme_id');
    }

    /**
     * config/project_types.php preset for this project's type — KPI
     * templates, risk categories, and the extra_fields catalogue for the
     * "+" picker. Returns null (not a fallback to "other") when project_type
     * isn't set, so callers (AIService) can distinguish "legacy project,
     * no type chosen yet" from "other" deliberately chosen.
     */
    public function typePreset(): ?array
    {
        if (! $this->project_type) {
            return null;
        }

        return config('project_types.options')[$this->project_type] ?? null;
    }

    /**
     * Get all activities for this project
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class, 'project_id');
    }

    /**
     * Get all KPIs for this project
     */
    public function kpis(): HasMany
    {
        return $this->hasMany(KPI::class, 'project_id');
    }

    /**
     * Get all budget lines for this project
     */
    public function budgetLines(): HasMany
    {
        return $this->hasMany(BudgetLine::class, 'project_id');
    }

    /**
     * Plan §B.8 — journaux de trésorerie (caisse/banque) de ce projet.
     */
    public function treasuryJournals(): HasMany
    {
        return $this->hasMany(TreasuryJournal::class, 'project_id');
    }

    /**
     * Plan §B.6 — plan de financement de ce projet (un bailleur, sa part,
     * ses tranches), distinct de funder_name (texte libre, non lié).
     */
    public function projectFunders(): HasMany
    {
        return $this->hasMany(ProjectFunder::class, 'project_id');
    }

    /**
     * Get all risks for this project
     */
    public function risks(): HasMany
    {
        return $this->hasMany(Risk::class, 'project_id');
    }

    /**
     * Get all AI recommendations for this project
     */
    public function aiRecommendations(): HasMany
    {
        return $this->hasMany(AIRecommendation::class, 'project_id');
    }

    /**
     * Versioned history of risk_score snapshots — see RiskScoreHistory and
     * recordRiskScore() below.
     */
    public function riskScoreHistory(): HasMany
    {
        return $this->hasMany(RiskScoreHistory::class, 'project_id');
    }

    /**
     * Snapshots persisted by AIService::forecastBudget() on every call — see
     * AIService::backtestBudgetForecasts(), which reads these back to score
     * past forecasts against what actually happened.
     */
    public function budgetForecasts(): HasMany
    {
        return $this->hasMany(BudgetForecast::class, 'project_id');
    }

    /**
     * Single entry point for persisting a newly-computed risk_score
     * (AIService::predictRisks()/calculateRiskScore()) — updates the live
     * column AND appends a RiskScoreHistory row in one place, so the two can
     * never drift apart the way two separate `$project->update(...)` call
     * sites (AIController::predictRisks(), ScanProjectPredictions) would.
     */
    public function recordRiskScore(float $riskScore, string $riskLevel, array $factors = []): void
    {
        $this->update(['risk_score' => $riskScore]);

        $this->riskScoreHistory()->create([
            'risk_score' => $riskScore,
            'risk_level' => $riskLevel,
            'factors' => $factors,
        ]);
    }

    /**
     * Get all field forms for this project
     */
    public function fieldForms(): HasMany
    {
        return $this->hasMany(FieldForm::class, 'project_id');
    }

    /**
     * Get all discussion comments for this project
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class, 'project_id');
    }

    /**
     * Periodic quick status posts from team members (see CheckInController).
     */
    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class, 'project_id');
    }

    /**
     * Objectifs (OKR), distincts des KPI — voir GoalController.
     */
    public function goals(): HasMany
    {
        return $this->hasMany(Goal::class, 'project_id');
    }

    public function goalGroups(): HasMany
    {
        return $this->hasMany(GoalGroup::class, 'project_id');
    }

    /**
     * Project team ("équipe" on the creation form) — same shape as
     * Programme::members().
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_user');
    }

    /**
     * Plan §5.4 — hypothèses du projet, distinctes des risques.
     */
    public function assumptions(): HasMany
    {
        return $this->hasMany(Assumption::class, 'project_id');
    }

    /**
     * Plan §5.2 — entrées du cadre logique du projet.
     */
    public function logframeEntries(): HasMany
    {
        return $this->hasMany(LogframeEntry::class, 'project_id');
    }
}
