<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * §5.4 — a distinct "assumption" (Hypothèse) concept that the risk register
 * has no equivalent for. Status changes are traced in assumption_history via
 * the updated() hook, mirroring Risk::booted()/RiskHistory.
 */
class Assumption extends Model
{
    use HasFactory;

    /**
     * Transient, never persisted: an optional justification for the next
     * status change, read by the updated() hook that logs AssumptionHistory.
     */
    public ?string $statusChangeNote = null;

    public const STATUSES = ['valid', 'at_risk', 'invalidated'];

    protected $fillable = [
        'project_id',
        'goal_id',
        'description',
        'status',
        'contingency_plan',
        'owner_id',
    ];

    protected $casts = [
        'status' => 'string',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class, 'goal_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(AssumptionHistory::class, 'assumption_id')->latest();
    }

    protected static function booted()
    {
        static::updated(function ($assumption) {
            if ($assumption->wasChanged('status')) {
                $assumption->histories()->create([
                    'old_status' => $assumption->getOriginal('status'),
                    'new_status' => $assumption->status,
                    'changed_by' => auth()->id(),
                    'note' => $assumption->statusChangeNote,
                ]);
            }
        });
    }
}
