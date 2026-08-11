<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A persisted snapshot of Project::risk_score at the moment it was computed
 * (AIService::calculateRiskScore(), via Project::recordRiskScore()) — lets
 * "why was this project at 82 on this date" be answered from history instead
 * of only ever seeing the latest overwritten value on projects.risk_score.
 */
class RiskScoreHistory extends Model
{
    protected $table = 'risk_score_history';

    protected $fillable = [
        'project_id',
        'risk_score',
        'risk_level',
        'factors',
    ];

    protected $casts = [
        'risk_score' => 'float',
        'factors' => 'json',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }
}
