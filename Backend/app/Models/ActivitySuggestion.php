<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plan §I — même famille que RiskSuggestion/KpiSuggestion : un point de
 * départ IA à accepter/affiner ou rejeter, jamais une Activity créée
 * directement (voir GoalController::acceptActivitySuggestion()).
 */
class ActivitySuggestion extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'goal_id',
        'name',
        'description',
        'justification',
        'status',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class, 'goal_id');
    }
}
