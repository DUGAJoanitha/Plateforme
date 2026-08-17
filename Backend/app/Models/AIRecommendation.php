<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AIRecommendation extends Model
{
    use HasFactory;

    protected $table = 'ai_recommendations';

    protected $fillable = [
        'project_id',
        'type',
        'source_type',
        'source_id',
        'content',
        'confidence',
        'generated_at',
        'read_at',
    ];

    protected $casts = [
        'generated_at' => 'datetime',
        'read_at' => 'datetime',
        'confidence' => 'float',
    ];

    /**
     * Get the project this recommendation belongs to
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * Mark recommendation as read
     */
    public function markAsRead(): void
    {
        $this->update(['read_at' => now()]);
    }

    /**
     * Idempotent writer shared by every recommendation source
     * (App\Console\Commands\ScanProjectPredictions, AIController::analyze()):
     * re-running the same condition updates the existing unread
     * recommendation in place instead of piling up duplicates. Dedup key is
     * (project_id, type, source_type, source_id) — `type` is included so a
     * single caller emitting several recommendation types under the same
     * source_type (e.g. AIController::analyze()'s 'manual_analysis') doesn't
     * collapse them into one.
     *
     * $extra carries source-specific payload merged into the same content
     * JSON (e.g. the historical risk a mitigation recommendation was drawn
     * from — see GenerateRiskMitigationRecommendationJob). Optional and
     * empty by default, so every pre-existing caller keeps producing exactly
     * the same four-key content it always did.
     */
    public static function upsertFor(
        Project $project,
        string $type,
        string $sourceType,
        ?int $sourceId,
        string $title,
        string $description,
        string $priority,
        float $confidence,
        array $extra = []
    ): self {
        $content = json_encode([...compact('type', 'title', 'description', 'priority'), ...$extra], JSON_UNESCAPED_UNICODE);

        $existing = static::where('project_id', $project->id)
            ->where('type', $type)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereNull('read_at')
            ->first();

        if ($existing) {
            $existing->update(['content' => $content, 'confidence' => $confidence, 'generated_at' => now()]);

            return $existing;
        }

        return static::create([
            'project_id' => $project->id,
            'type' => $type,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'content' => $content,
            'confidence' => $confidence,
            'generated_at' => now(),
        ]);
    }

    /**
     * The condition that raised a recommendation no longer holds — dismiss
     * it the same way a human would once resolved, rather than leaving a
     * stale recommendation sitting unread forever.
     */
    public static function resolveFor(Project $project, string $sourceType, ?int $sourceId): void
    {
        static::where('project_id', $project->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }
}
