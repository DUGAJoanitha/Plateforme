<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plan §6.3 — circuit de réallocation budgétaire : une demande de transfert
 * d'une partie de l'enveloppe d'une ligne vers une autre. Entièrement additif
 * (aucun comportement existant de BudgetLine/Expense n'est modifié), statut
 * pending par défaut, décision approuvée/rejetée par un gestionnaire.
 */
class BudgetReallocationRequest extends Model
{
    use HasFactory;

    protected $table = 'budget_reallocation_requests';

    protected $fillable = [
        'from_budget_line_id',
        'to_budget_line_id',
        'amount',
        'requested_by',
        'approved_by',
        'status',
        'approved_at',
        'reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'approved_at' => 'datetime',
    ];

    public function fromBudgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class, 'from_budget_line_id');
    }

    public function toBudgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class, 'to_budget_line_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
