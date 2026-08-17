<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Risk extends Model
{
    use HasFactory;

    /**
     * Transient, never persisted: an optional justification for the next
     * status change, read by the updated() hook that logs RiskHistory.
     * Declared as a real property so it bypasses Eloquent's attribute
     * mechanics (magic __set/$attributes) entirely — assigning it never
     * touches the database.
     */
    public ?string $statusChangeNote = null;

    // Thresholds for score = probability × impact (both 1-5, so score caps at
    // 25) — the single source of truth for what "critical"/"high" mean for a
    // Risk. AIService::calculateRiskScore()/identifyRiskFactors() reference
    // these directly rather than duplicating the numbers.
    public const CRITICAL_THRESHOLD = 20;
    public const HIGH_THRESHOLD = 15;
    public const MEDIUM_THRESHOLD = 8;

    /**
     * Categories consistent with the NGO/institutional sector (cahier des
     * charges) — kept as a plain string + Rule::in() validation rather than
     * a native DB enum, so the list can be extended without a migration.
     */
    public const CATEGORIES = ['Logistique', 'Financier', 'Sécurité', 'Ressources humaines', 'Technique'];

    protected $table = 'risks';

    protected $fillable = [
        'project_id',
        'source_type',
        'source_id',
        'title',
        'description',
        'category',
        'probability',
        'impact',
        'score',
        'mitigation',
        // A7/B5 — comment ce risque a été réellement résolu, pour nourrir
        // les recommandations sur un futur risque similaire (voir
        // AIService::findSimilarResolvedRisks()).
        'resolution_note',
        'status',
        'owner_id',
        'identified_by',
        'identified_at',
        'closed_at',
    ];

    protected $casts = [
        'probability' => 'integer',
        'impact' => 'integer',
        'score' => 'float',
        'identified_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    /**
     * Get the project that owns this risk
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * The user responsible for following up on this risk (distinct from who
     * declared it — see identifiedBy()).
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Who declared this risk.
     */
    public function identifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'identified_by');
    }

    /**
     * Status-change audit trail (Priority 7) — one row per transition,
     * logged automatically by the updated() hook below.
     */
    public function histories(): HasMany
    {
        return $this->hasMany(RiskHistory::class, 'risk_id')->orderByDesc('changed_at');
    }

    /**
     * Calculate risk score (probability * impact)
     */
    public function calculateScore(): void
    {
        $this->score = $this->probability * $this->impact;
    }

    /**
     * source_type is null for a risk a human typed in (RiskController::store())
     * — non-null ('activity_delay'/'budget_overrun'/'kpi_off_track') marks one
     * the app detected on its own from real project data (see
     * App\Console\Commands\ScanDetectedRisks).
     */
    public function isAutoDetected(): bool
    {
        return $this->source_type !== null;
    }

    /**
     * Get risk level (LOW, MEDIUM, HIGH, CRITICAL)
     */
    public function getRiskLevel(): string
    {
        $score = $this->probability * $this->impact;
        if ($score >= self::CRITICAL_THRESHOLD) {
            return 'CRITICAL';
        } elseif ($score >= self::HIGH_THRESHOLD) {
            return 'HIGH';
        } elseif ($score >= self::MEDIUM_THRESHOLD) {
            return 'MEDIUM';
        }
        return 'LOW';
    }

    protected static function booted()
    {
        static::saving(function ($risk) {
            $risk->calculateScore();

            if ($risk->isDirty('status') && $risk->status === 'closed' && !$risk->closed_at) {
                $risk->closed_at = now();
            }
        });

        // wasChanged()/getOriginal() are read here (in updated(), not saved())
        // specifically because Eloquent only refreshes $original after ALL
        // save-related events fire — at this point getOriginal('status')
        // still reliably returns the pre-update value.
        static::updated(function ($risk) {
            if ($risk->wasChanged('status')) {
                $risk->histories()->create([
                    'previous_status' => $risk->getOriginal('status'),
                    'new_status' => $risk->status,
                    'changed_by' => auth()->id(),
                    'changed_at' => now(),
                    'note' => $risk->statusChangeNote,
                ]);
            }
        });
    }
}
