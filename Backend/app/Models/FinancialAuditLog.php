<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only trail of every submit/validate/reject action taken on an
 * Expense — distinct from the generic AuditLog (auth/onboarding events).
 * No updated_at column: entries are immutable once written.
 */
class FinancialAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'expense_id',
        'performed_by',
        'action',
        'notes',
    ];

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class, 'expense_id');
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
