<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Naming correspondence (Priority 7 of the field-collection security
 * correction — documented deliberately instead of renamed, since none of
 * these are wrong, just inconsistent across the module, and renaming a
 * live column is never worth the migration risk for a cosmetic fix):
 *
 * - "the user tied to this row" is named differently on every table that
 *   has one: FieldSubmission.agent_id, Activity.responsible_id,
 *   KPIMeasure.collected_by. All three are a plain FK to users.id.
 * - FieldSubmission's FK to field_forms is the short form_id, while
 *   FraudCheckResult's FK to field_submissions is the fully-qualified
 *   field_submission_id — two different FK-naming conventions coexist in
 *   this module.
 */
class FieldSubmission extends Model
{
    use HasFactory;

    protected $table = 'field_submissions';

    protected $fillable = [
        'form_id',
        'agent_id',
        'activity_id',
        'data_json',
        'gps_lat',
        'gps_lng',
        'captured_at',
        'photos_json',
        'photo_hashes',
        'signature_url',
        'signature_hash',
        'ai_flags',
        'synced_at',
        'status',
        'validation_notes',
        // A4 — estimation indicative du nombre de personnes sur la photo
        // (vision IA), voir AIService::estimateHeadcount().
        'photo_headcount_estimate',
        'photo_headcount_confidence',
        // Module 4 (RGPD) — trace de l'anonymisation des visages appliquée
        // après validation du comptage, voir App\Services\FaceBlurService.
        'face_blur_status',
        'faces_blurred_count',
        'faces_blurred_at',
    ];

    protected $casts = [
        'data_json' => 'json',
        'photos_json' => 'json',
        'photo_hashes' => 'json',
        'ai_flags' => 'json',
        'synced_at' => 'datetime',
        'captured_at' => 'datetime',
        'faces_blurred_at' => 'datetime',
        'gps_lat' => 'float',
        'gps_lng' => 'float',
    ];

    // Flagged-submission review screen (Frontend/app/pages/field/review.vue)
    // needs full URLs to actually display the photos/signature, not the raw
    // storage paths, and signature_verified to show the tamper-check result
    // without a second request.
    protected $appends = ['photo_urls', 'signature_display_url', 'signature_verified'];

    /**
     * photos_json stores relative `public` disk paths — same
     * defensive-double-encoding handling as recordKpiMeasureFromSubmission()
     * for data_json, since photos_json has the same historical quirk.
     */
    public function getPhotoUrlsAttribute(): array
    {
        $paths = $this->photos_json ?? [];
        if (is_string($paths)) {
            $paths = json_decode($paths, true) ?? [];
        }

        return collect($paths)->map(fn ($path) => Storage::disk('public')->url($path))->all();
    }

    /**
     * signature_url is the raw storage path (a real DB column, kept as-is)
     * — this is the full, directly-renderable URL a reviewer's <img> needs.
     */
    public function getSignatureDisplayUrlAttribute(): ?string
    {
        return $this->signature_url ? Storage::disk('public')->url($this->signature_url) : null;
    }

    public function getSignatureVerifiedAttribute(): ?bool
    {
        return $this->verifySignatureIntegrity();
    }

    /**
     * Recomputes the sha256 of the currently-stored signature file and
     * compares it to signature_hash (recorded at submission time) — proves
     * the file on disk is still exactly what the agent signed, not swapped
     * afterward. Null (no signature captured, or the file is missing) means
     * "nothing to verify", distinct from an actual mismatch — callers should
     * treat those differently rather than both as "unverified".
     */
    public function verifySignatureIntegrity(): ?bool
    {
        if (!$this->signature_url || !$this->signature_hash) {
            return null;
        }

        $path = Storage::disk('public')->path($this->signature_url);
        if (!is_file($path)) {
            return null;
        }

        return hash_file('sha256', $path) === $this->signature_hash;
    }

    /**
     * Get the form this submission belongs to
     */
    public function form(): BelongsTo
    {
        return $this->belongsTo(FieldForm::class, 'form_id');
    }

    /**
     * A form is always tied to one specific activity once created through
     * the normal flow (FieldController::storeForm() requires activity_id) —
     * it's that activity's one deliverable. Plan §G: evidence clearing the
     * anti-fraud check (job's clean path, or a flag lifted as a false
     * positive — FieldController::clearFlag()) no longer closes the
     * activity outright; it only moves it to 'awaiting_validation', so a
     * human (Responsable S&E) still has to look at the KPI value and the
     * justificatif before the activity counts as done — see
     * completeLinkedActivity() below, the only path that still does that.
     */
    public function markLinkedActivityAwaitingValidation(): void
    {
        $activityId = $this->form?->activity_id;
        if ($activityId === null) {
            return;
        }

        Activity::find($activityId)?->markAwaitingValidation();
    }

    /**
     * Plan §G — the ONLY path that actually closes a FieldForm-linked
     * activity out: FieldController::validateSubmission(), the Responsable
     * S&E's explicit approval. Never touches a 'cancelled' activity, and
     * update() is a no-op if it's already 'completed' — Activity::updated()'s
     * notifyManagersOfCompletion()/generateClosureReport() only fire on an
     * actual status transition.
     */
    public function completeLinkedActivity(): void
    {
        $activityId = $this->form?->activity_id;
        if ($activityId === null) {
            return;
        }

        $activity = Activity::find($activityId);
        if ($activity && $activity->status !== 'cancelled') {
            $activity->update(['status' => 'completed', 'progress' => 100]);
        }
    }

    /**
     * Get the agent who submitted this
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    /**
     * Get the activity this submission is linked to
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'activity_id');
    }

    /**
     * Automated fraud/anomaly checks run against this submission (Priority 1).
     */
    public function fraudCheckResults(): HasMany
    {
        return $this->hasMany(FraudCheckResult::class, 'field_submission_id');
    }

    /**
     * Get location as array
     */
    public function getLocation(): array
    {
        return [
            'latitude' => $this->gps_lat,
            'longitude' => $this->gps_lng,
        ];
    }

    /**
     * Validate submission
     */
    public function validate(): void
    {
        $this->update(['status' => 'validated']);
    }

    /**
     * Mark as synced
     */
    public function markSynced(): void
    {
        $this->update(['synced_at' => now()]);
    }
}
