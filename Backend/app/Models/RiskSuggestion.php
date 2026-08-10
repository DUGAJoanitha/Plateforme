<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RiskSuggestion extends Model
{
    use HasFactory;

    protected $table = 'risk_suggestions';

    protected $fillable = [
        'project_id',
        'title',
        'category',
        'probability',
        'impact',
        'justification',
        'status',
    ];

    protected $casts = [
        'probability' => 'integer',
        'impact' => 'integer',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }
}
