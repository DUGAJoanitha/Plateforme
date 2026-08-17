<?php

namespace App\Services;

use App\Models\FieldSubmission;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Automated first-pass checks on field-collected evidence (Phase 4):
 * duplicate photo detection (same file re-submitted as "proof" of a different
 * visit), basic GPS plausibility, EXIF consistency, and (see
 * checkVisualPlausibility()) an actual AI vision judgment of the photo's
 * content. Every check always returns a result (including a 'pass') so
 * ValidateFieldSubmissionEvidenceJob can persist a complete audit trail as
 * FraudCheckResult rows — a 'flagged' result on any check moves the
 * submission to the 'flagged_fraud' status, blocking direct validation
 * until a coordinator/se_manager clears it (see FieldController::clearFlag).
 */
class EvidenceValidationService
{
    public function __construct(private readonly AIService $aiService)
    {
    }

    public function evaluate(FieldSubmission $submission): array
    {
        return [
            $this->checkDuplicatePhotos($submission),
            $this->checkGpsPlausibility($submission),
            $this->checkPhotoMetadata($submission),
            $this->checkVisualPlausibility($submission),
            $this->checkHeadcountCoherence($submission),
        ];
    }

    /**
     * Module 4, point 3 — algorithme de cohérence : confronte le nombre de
     * bénéficiaires DÉCLARÉ par l'agent au nombre de personnes réellement
     * comptées sur la photo (AIService::estimateHeadcount()).
     *
     * Volontairement asymétrique. Sur-déclarer (« 40 participants » sur une
     * photo qui en montre 12) est exactement le schéma de fraude que ce
     * module existe pour attraper, et déclenche un signalement. L'inverse —
     * plus de monde sur la photo que déclaré — est banal et sans intérêt
     * frauduleux (passants, familles, personnes non éligibles au comptage) :
     * il ne produit qu'un avertissement, jamais un blocage.
     *
     * La tolérance est à la fois relative (25 %) et absolue (2 personnes
     * minimum) : sans le plancher absolu, « 3 déclarés / 4 comptés »
     * dépasserait le seuil relatif alors que c'est du bruit de comptage.
     */
    private function checkHeadcountCoherence(FieldSubmission $submission): array
    {
        $declared = $this->declaredHeadcount($submission);

        if ($declared === null) {
            return ['check_type' => 'headcount_coherence', 'result' => 'pass', 'details' => ['reason' => 'no_declared_count']];
        }

        $estimate = $this->resolveHeadcountEstimate($submission);

        if ($estimate === null) {
            return [
                'check_type' => 'headcount_coherence',
                'result' => 'warning',
                'details' => [
                    'reason' => 'estimate_unavailable',
                    'message' => "Comptage automatique indisponible sur la photo — la cohérence du nombre déclaré ({$declared}) n'a pas pu être vérifiée.",
                ],
            ];
        }

        $tolerance = max(2, (int) ceil($declared * 0.25));
        $gap = $declared - $estimate['count'];

        $details = [
            'declared' => $declared,
            'estimated' => $estimate['count'],
            'confidence' => $estimate['confidence'],
            'tolerance' => $tolerance,
        ];

        if (abs($gap) <= $tolerance) {
            return ['check_type' => 'headcount_coherence', 'result' => 'pass', 'details' => $details];
        }

        if ($gap < 0) {
            return [
                'check_type' => 'headcount_coherence',
                'result' => 'warning',
                'details' => [
                    ...$details,
                    'message' => "La photo montre plus de personnes (~{$estimate['count']}) que le nombre déclaré ({$declared}).",
                ],
            ];
        }

        // Une estimation de faible confiance (foule dense, extérieur, plus de
        // 30 personnes) ne suffit jamais à accuser quelqu'un de fraude — elle
        // remonte comme avertissement dans la piste d'audit, sans bloquer.
        if ($estimate['confidence'] === 'low') {
            return [
                'check_type' => 'headcount_coherence',
                'result' => 'warning',
                'details' => [
                    ...$details,
                    'message' => "Écart important entre le nombre déclaré ({$declared}) et le comptage sur la photo (~{$estimate['count']}), mais la confiance du comptage est faible — à vérifier manuellement.",
                ],
            ];
        }

        return [
            'check_type' => 'headcount_coherence',
            'result' => 'flagged',
            'details' => [
                ...$details,
                'message' => "Le nombre de bénéficiaires déclaré ({$declared}) dépasse nettement le nombre de personnes comptées sur la photo (~{$estimate['count']}).",
            ],
        ];
    }

    /**
     * Le nombre déclaré vient en priorité du champ que le formulaire
     * lui-même désigne comme sa valeur numérique (FieldForm::kpi_value_field,
     * déjà utilisé par FieldController::recordKpiMeasureFromSubmission()) —
     * c'est la seule source explicitement configurée, donc la seule fiable.
     * À défaut, on reconnaît les intitulés de champ usuels d'un comptage de
     * personnes. Aucun des deux ne donne un nombre exploitable ⇒ null, et la
     * vérification de cohérence ne s'applique tout simplement pas.
     */
    private function declaredHeadcount(FieldSubmission $submission): ?int
    {
        $data = $submission->data_json;
        if (is_string($data)) {
            $data = json_decode($data, true) ?? [];
        }

        if (!is_array($data) || $data === []) {
            return null;
        }

        $configuredField = $submission->form?->kpi_value_field;
        if ($configuredField) {
            $value = data_get($data, $configuredField);
            if (is_numeric($value) && $value >= 0) {
                return (int) $value;
            }
        }

        foreach ($data as $key => $value) {
            if (is_numeric($value) && $value >= 0 && preg_match('/b[ée]n[ée]ficiaire|participant|personne|pr[ée]sent|effectif|headcount|attendance/i', (string) $key)) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * L'estimation est normalement produite par EstimateSubmissionHeadcountJob,
     * mais rien ne garantit qu'il ait déjà tourné quand cette vérification
     * s'exécute (les deux jobs sont dispatchés ensemble). On la calcule donc
     * ici si elle manque, en la persistant : le job restant devient alors un
     * no-op grâce à sa propre garde, et il n'y a jamais deux appels vision
     * facturés pour la même photo.
     */
    private function resolveHeadcountEstimate(FieldSubmission $submission): ?array
    {
        if ($submission->photo_headcount_estimate !== null) {
            return [
                'count' => (int) $submission->photo_headcount_estimate,
                'confidence' => $submission->photo_headcount_confidence ?? 'low',
            ];
        }

        $photos = $submission->photos_json;
        if (is_string($photos)) {
            $photos = json_decode($photos, true) ?? [];
        }

        $firstPhoto = $photos[0] ?? null;
        if (!$firstPhoto) {
            return null;
        }

        $estimate = $this->aiService->estimateHeadcount($firstPhoto);
        if ($estimate === null) {
            return null;
        }

        $submission->update([
            'photo_headcount_estimate' => $estimate['count'],
            'photo_headcount_confidence' => $estimate['confidence'],
        ]);

        return $estimate;
    }

    private function checkDuplicatePhotos(FieldSubmission $submission): array
    {
        $duplicates = $this->findDuplicatePhotos($submission);

        if (empty($duplicates)) {
            return ['check_type' => 'duplicate_photo', 'result' => 'pass', 'details' => []];
        }

        return [
            'check_type' => 'duplicate_photo',
            'result' => 'flagged',
            'details' => [
                'message' => 'Une ou plusieurs photos de cette soumission ont déjà été utilisées dans une autre soumission.',
                'submission_ids' => $duplicates,
            ],
        ];
    }

    private function checkGpsPlausibility(FieldSubmission $submission): array
    {
        if ($submission->gps_lat === null || $submission->gps_lng === null) {
            return ['check_type' => 'gps_out_of_bounds', 'result' => 'pass', 'details' => []];
        }

        $zone = $submission->form->project;

        // All four bounds unset means the org has deliberately disabled
        // geofencing for this project (e.g. no fixed operating area).
        if ($zone->reference_lat_min === null && $zone->reference_lat_max === null
            && $zone->reference_lng_min === null && $zone->reference_lng_max === null) {
            return ['check_type' => 'gps_out_of_bounds', 'result' => 'pass', 'details' => []];
        }

        if (!$this->isOutOfBounds($submission, $zone)) {
            return ['check_type' => 'gps_out_of_bounds', 'result' => 'pass', 'details' => []];
        }

        return [
            'check_type' => 'gps_out_of_bounds',
            'result' => 'flagged',
            'details' => ['message' => 'Les coordonnées GPS déclarées sont en dehors de la zone géographique attendue.'],
        ];
    }

    /**
     * Deliberately scoped to the whole project, not just the submitting
     * agent — the same photo reused by two different agents on two
     * different visits is exactly the fraud pattern this check exists to
     * catch (cahier des charges example).
     */
    private function findDuplicatePhotos(FieldSubmission $submission): array
    {
        $hashes = $submission->photo_hashes ?? [];
        if (empty($hashes)) {
            return [];
        }

        $projectId = $submission->form->project_id;

        $matches = FieldSubmission::whereHas('form', fn ($q) => $q->where('project_id', $projectId))
            ->where('id', '!=', $submission->id)
            ->whereNotNull('photo_hashes')
            ->get()
            ->filter(function ($other) use ($hashes) {
                return !empty(array_intersect($hashes, $other->photo_hashes ?? []));
            })
            ->pluck('id')
            ->values()
            ->all();

        return $matches;
    }

    /**
     * The only check in this class that isn't a fixed rule — sends the
     * photo itself to a vision-capable model (AIService::analyzePhotoPlausibility())
     * to judge whether its content is plausible for the declared activity,
     * a dimension hash/GPS/EXIF comparisons can't see at all. Persists the
     * raw verdict on the submission itself (ai_flags) so a reviewer can see
     * the AI's reasoning even when it didn't flag anything.
     */
    private function checkVisualPlausibility(FieldSubmission $submission): array
    {
        $photos = $submission->photos_json;
        if (is_string($photos)) {
            $photos = json_decode($photos, true) ?? [];
        }

        if (empty($photos)) {
            return ['check_type' => 'ai_visual_analysis', 'result' => 'pass', 'details' => []];
        }

        $submission->loadMissing('activity', 'form');

        $verdict = $this->aiService->analyzePhotoPlausibility(
            $photos[0],
            $submission->activity?->name,
            $submission->form?->name
        );

        $submission->update(['ai_flags' => $verdict]);

        if ($verdict['result'] === 'unavailable') {
            return [
                'check_type' => 'ai_visual_analysis',
                'result' => 'warning',
                'details' => ['message' => $verdict['reason'] ?? "Vérification IA indisponible — à vérifier manuellement."],
            ];
        }

        if ($verdict['result'] !== 'flagged') {
            return ['check_type' => 'ai_visual_analysis', 'result' => 'pass', 'details' => []];
        }

        return [
            'check_type' => 'ai_visual_analysis',
            'result' => 'flagged',
            'details' => [
                'message' => 'L\'analyse IA juge le contenu de la photo peu plausible pour l\'activité déclarée'
                    . ($verdict['reason'] ? " : {$verdict['reason']}" : '.'),
            ],
        ];
    }

    private function isOutOfBounds(FieldSubmission $submission, \App\Models\Project $zone): bool
    {
        return ($zone->reference_lat_min !== null && $submission->gps_lat < $zone->reference_lat_min)
            || ($zone->reference_lat_max !== null && $submission->gps_lat > $zone->reference_lat_max)
            || ($zone->reference_lng_min !== null && $submission->gps_lng < $zone->reference_lng_min)
            || ($zone->reference_lng_max !== null && $submission->gps_lng > $zone->reference_lng_max);
    }

    /**
     * Compares the first photo's embedded EXIF (real capture date + GPS)
     * against what the agent declared. A photo with no readable EXIF only
     * ever produces a 'warning' — many phones/cameras strip it, and that
     * alone is not evidence of fraud — never 'flagged'.
     */
    private function checkPhotoMetadata(FieldSubmission $submission): array
    {
        $photos = $submission->photos_json;
        if (is_string($photos)) {
            $photos = json_decode($photos, true) ?? [];
        }

        if (empty($photos)) {
            return ['check_type' => 'metadata_inconsistency', 'result' => 'pass', 'details' => ['reason' => 'no_photo']];
        }

        return $this->evaluateExifMetadata(
            $this->readExif($photos[0]),
            $submission->captured_at,
            $submission->gps_lat,
            $submission->gps_lng
        );
    }

    private function readExif(string $relativePath): ?array
    {
        if (!function_exists('exif_read_data')) {
            return null;
        }

        $path = Storage::disk('public')->path($relativePath);
        if (!is_file($path)) {
            return null;
        }

        $exif = @exif_read_data($path);

        return $exif ?: null;
    }

    /**
     * Pure comparison logic, deliberately decoupled from file I/O so it can
     * be unit-tested with a synthetic EXIF array instead of a real JPEG
     * fixture carrying embedded EXIF tags.
     */
    public function evaluateExifMetadata(?array $exif, ?Carbon $capturedAt, ?float $gpsLat, ?float $gpsLng): array
    {
        if (!$exif || (!isset($exif['DateTimeOriginal']) && !isset($exif['GPSLatitude']))) {
            return ['check_type' => 'metadata_inconsistency', 'result' => 'warning', 'details' => ['reason' => 'no_exif_data']];
        }

        $mismatches = [];

        if (isset($exif['DateTimeOriginal']) && $capturedAt) {
            $exifDate = \DateTime::createFromFormat('Y:m:d H:i:s', $exif['DateTimeOriginal']);
            if ($exifDate && abs($exifDate->getTimestamp() - $capturedAt->getTimestamp()) / 3600 > 48) {
                $mismatches[] = 'date';
            }
        }

        $exifGps = $this->extractExifGps($exif);
        if ($exifGps !== null && $gpsLat !== null && $gpsLng !== null) {
            if ($this->haversineKm($exifGps[0], $exifGps[1], $gpsLat, $gpsLng) > 5) {
                $mismatches[] = 'gps';
            }
        }

        if (!empty($mismatches)) {
            return [
                'check_type' => 'metadata_inconsistency',
                'result' => 'flagged',
                'details' => [
                    'message' => 'Les métadonnées EXIF de la photo ne correspondent pas aux données déclarées.',
                    'mismatches' => $mismatches,
                ],
            ];
        }

        return ['check_type' => 'metadata_inconsistency', 'result' => 'pass', 'details' => []];
    }

    private function extractExifGps(array $exif): ?array
    {
        if (!isset($exif['GPSLatitude'], $exif['GPSLongitude'], $exif['GPSLatitudeRef'], $exif['GPSLongitudeRef'])) {
            return null;
        }

        return [
            $this->dmsToDecimal($exif['GPSLatitude'], $exif['GPSLatitudeRef']),
            $this->dmsToDecimal($exif['GPSLongitude'], $exif['GPSLongitudeRef']),
        ];
    }

    private function dmsToDecimal(array $dms, string $ref): float
    {
        $decimal = $this->fracToFloat($dms[0]) + ($this->fracToFloat($dms[1]) / 60) + ($this->fracToFloat($dms[2]) / 3600);

        return in_array($ref, ['S', 'W'], true) ? -$decimal : $decimal;
    }

    private function fracToFloat(string $frac): float
    {
        if (str_contains($frac, '/')) {
            [$num, $den] = explode('/', $frac);

            return (float) $den !== 0.0 ? (float) $num / (float) $den : 0.0;
        }

        return (float) $frac;
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadiusKm = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
