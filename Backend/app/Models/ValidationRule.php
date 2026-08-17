<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Configurable, per-organisation informational threshold for expense
 * submissions (see FinanceController::submitExpense). Purely informational:
 * crossing it only triggers a courtesy notification to the project's
 * coordinator — it never grants or restricts validation authority, which
 * always belongs solely to the accountant role.
 */
class ValidationRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'organisation_id',
        'threshold_amount',
        // Plan §H — second, higher informational threshold: notifies
        // super_admin (direction) in addition to threshold_amount's
        // accountant heads-up. Null = disabled for this org.
        'director_alert_threshold',
        'active',
    ];

    protected $casts = [
        'threshold_amount' => 'decimal:2',
        'director_alert_threshold' => 'decimal:2',
        'active' => 'boolean',
    ];

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class, 'organisation_id');
    }
}
