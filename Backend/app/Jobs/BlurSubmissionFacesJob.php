<?php

namespace App\Jobs;

use App\Models\FieldSubmission;
use App\Services\FaceBlurService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Module 4, point 4 (RGPD) — floute les visages une fois le comptage validé
 * par le relecteur, pas à la soumission : les vérifications anti-fraude
 * (plausibilité visuelle, comptage des bénéficiaires) ont besoin de la photo
 * ORIGINALE, et le relecteur doit pouvoir la regarder pour trancher. C'est
 * seulement au moment où la soumission est acceptée que la photo entre dans
 * le stockage définitif — donc que l'anonymisation doit être appliquée.
 *
 * Dispatché plutôt qu'appelé en ligne pour la même raison que
 * EstimateSubmissionHeadcountJob : détection + réécriture de plusieurs
 * images peuvent prendre plusieurs secondes et ne doivent jamais bloquer la
 * réponse de validation.
 *
 * Idempotent : une soumission déjà anonymisée n'est jamais retraitée (un
 * second passage flouterait des zones déjà floutées, voire des faux positifs
 * sur une image dégradée).
 */
class BlurSubmissionFacesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private readonly int $submissionId)
    {
    }

    public function handle(FaceBlurService $faceBlur): void
    {
        $submission = FieldSubmission::find($this->submissionId);

        if (!$submission || $submission->face_blur_status === 'blurred') {
            return;
        }

        $result = $faceBlur->blurSubmissionPhotos($submission);

        $submission->update([
            'face_blur_status' => $result['status'],
            'faces_blurred_count' => $result['faces_blurred'],
            // Horodate la TENTATIVE, y compris quand elle se solde par
            // 'unavailable' : savoir quand on a essayé sans y parvenir est
            // précisément ce qui permet de relancer l'anonymisation plus tard.
            'faces_blurred_at' => now(),
        ]);
    }
}
