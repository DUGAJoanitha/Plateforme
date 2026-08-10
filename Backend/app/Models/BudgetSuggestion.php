<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BudgetSuggestion extends Model
{
    use HasFactory;

    protected $table = 'budget_suggestions';

    protected $fillable = [
        'project_id',
        'category',
        'suggested_amount',
        'justification',
        'status',
    ];

    protected $casts = [
        'suggested_amount' => 'decimal:2',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }
}
