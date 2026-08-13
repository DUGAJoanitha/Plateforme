<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plan §B.6 — une tranche de financement attendue/reçue d'un bailleur pour
 * un projet (ex. "Tranche 1 reçue, Tranche 2 conditionnée par le rapport").
 */
class FunderTranche extends Model
{
    use HasFactory;

    public const STATUSES = ['pending', 'received', 'conditioned'];

    protected $fillable = [
        'project_funder_id',
        'label',
        'expected_amount',
        'received_amount',
        'expected_date',
        'received_date',
        'status',
        'condition_note',
    ];

    protected $casts = [
        'expected_amount' => 'decimal:2',
        'received_amount' => 'decimal:2',
        'expected_date' => 'date',
        'received_date' => 'date',
    ];

    public function projectFunder(): BelongsTo
    {
        return $this->belongsTo(ProjectFunder::class, 'project_funder_id');
    }
}
