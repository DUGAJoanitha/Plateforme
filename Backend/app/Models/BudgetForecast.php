<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A persisted snapshot of AIService::forecastBudget()'s output, written on
 * every call so forecast accuracy/drift can be reviewed over time instead of
 * only ever seeing the latest live computation.
 */
class BudgetForecast extends Model
{
    protected $fillable = [
        'project_id',
        'horizon_months',
        'current_spent',
        'budget_allocated',
        'burn_rate_monthly',
        'projected_spend',
        'will_over_budget',
        'months_until_depleted',
    ];

    protected $casts = [
        'current_spent' => 'decimal:2',
        'budget_allocated' => 'decimal:2',
        'burn_rate_monthly' => 'decimal:2',
        'projected_spend' => 'decimal:2',
        'will_over_budget' => 'boolean',
        'months_until_depleted' => 'decimal:1',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }
}
