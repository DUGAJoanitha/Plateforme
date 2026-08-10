<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KpiSuggestion extends Model
{
    use HasFactory;

    protected $table = 'kpi_suggestions';

    protected $fillable = [
        'project_id',
        'name',
        'unit',
        'target_value',
        'justification',
        'status',
    ];

    protected $casts = [
        'target_value' => 'float',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }
}
