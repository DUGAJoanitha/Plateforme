<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Goal extends Model
{
    use HasFactory;

    /**
     * Plan (fiche projet/finance avancée) §E — chaîne de résultats à 3
     * niveaux. 'result' (Résultat Attendu / Output) est le seul niveau
     * auquel une Activité peut se rattacher (ActivityController::store) et
     * le défaut pour tout nouvel objectif — c'est le niveau que TOUS les
     * objectifs occupaient déjà de fait avant que 'level' n'existe.
     */
    public const LEVELS = ['global', 'specific', 'result'];

    protected $fillable = [
        'project_id',
        'goal_group_id',
        'owner_id',
        'title',
        'description',
        'status',
        'due_date',
        // Plan §5.1 — décomposition de la chaîne de résultats (additif, défaut
        // 'specific' : les objectifs existants conservent leur comportement).
        'level',
        'parent_goal_id',
    ];

    protected $casts = [
        'due_date' => 'date',
    ];

    protected $appends = ['progress_percent', 'computed_status'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function goalGroup(): BelongsTo
    {
        return $this->belongsTo(GoalGroup::class, 'goal_group_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Plan §5.1 — Objectif Global parent (auto-référence) : null pour un
     * objectif de premier niveau.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Goal::class, 'parent_goal_id');
    }

    /**
     * Plan §5.1 — objectifs Spécifiques / Résultats Attendus enfants.
     */
    public function children(): HasMany
    {
        return $this->hasMany(Goal::class, 'parent_goal_id');
    }

    /**
     * Was a many-to-many (goal_activity pivot) — now a real hasMany, since
     * Activity.goal_id is mandatory (an activity belongs to exactly one
     * Goal, not several). Every read below (progress_percent/computed_status)
     * is unchanged: both already just read $this->activities as a plain
     * collection, agnostic to which relation type produced it.
     */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class, 'goal_id');
    }

    /**
     * KPIs (operational indicators) this Goal also draws progress from —
     * distinct from Activities but blended the same way (see
     * getProgressPercentAttribute()).
     */
    public function kpis(): BelongsToMany
    {
        // Explicit pivot keys: Laravel's default FK inference snake_cases the
        // related class name, and "KPI" (all-caps) becomes "k_p_i", not "kpi".
        return $this->belongsToMany(KPI::class, 'goal_kpi', 'goal_id', 'kpi_id');
    }

    /**
     * % d'avancement — jamais stocké, reflète toujours l'état courant des
     * liens.
     *
     * Pondération : si seules des Activities sont liées, la progression est
     * le %% d'Activities terminées (comportement historique, inchangé). Si
     * seuls des KPI sont liés, c'est la moyenne de leur performance
     * (KPI::calculatePerformance(), plafonnée à 100 par indicateur pour
     * qu'un dépassement de cible n'entraîne pas une moyenne > 100). Si les
     * deux types sont liés, c'est la MOYENNE SIMPLE des deux progressions
     * (chaque type pèse pour moitié, quel que soit le nombre d'éléments de
     * chaque côté) — un choix délibérément simple plutôt qu'une pondération
     * par nombre d'éléments, pour rester prévisible et facile à expliquer.
     */
    public function getProgressPercentAttribute(): float
    {
        $hasActivities = $this->activities->isNotEmpty();
        $hasKpis = $this->kpis->isNotEmpty();

        if (! $hasActivities && ! $hasKpis) {
            return 0.0;
        }

        $activityProgress = $hasActivities
            ? round(($this->activities->where('status', 'completed')->count() / $this->activities->count()) * 100, 1)
            : null;

        $kpiProgress = $hasKpis
            ? round($this->kpis->avg(fn (KPI $kpi) => min(100, $kpi->calculatePerformance())), 1)
            : null;

        if ($activityProgress !== null && $kpiProgress !== null) {
            return round(($activityProgress + $kpiProgress) / 2, 1);
        }

        return $activityProgress ?? $kpiProgress;
    }

    /**
     * Statut effectif : dérivé automatiquement de la progression et de
     * l'échéance dès qu'au moins une Activity OU un KPI est lié ; sinon
     * retombe sur le statut manuel stocké (objectif encore sans lien).
     */
    public function getComputedStatusAttribute(): string
    {
        if ($this->activities->isEmpty() && $this->kpis->isEmpty()) {
            return $this->attributes['status'] ?? 'not_started';
        }

        $progress = $this->progress_percent;

        if ($progress >= 100) {
            return 'achieved';
        }

        if ($this->due_date && $this->due_date->isPast()) {
            return 'late';
        }

        return $progress > 0 ? 'in_progress' : 'not_started';
    }
}
