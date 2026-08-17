<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KpiExtractionSuggestion extends Model
{
    use HasFactory;

    protected $table = 'kpi_extraction_suggestions';

    protected $fillable = [
        'project_id',
        'comment_id',
        'kpi_id',
        'suggested_value',
        'confidence',
        'excerpt',
        'status',
    ];

    protected $casts = [
        'suggested_value' => 'float',
        'confidence' => 'float',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function kpi(): BelongsTo
    {
        return $this->belongsTo(KPI::class, 'kpi_id');
    }

    public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class, 'comment_id');
    }
}
