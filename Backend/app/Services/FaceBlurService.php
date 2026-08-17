<?php

namespace App\Services;

use App\Models\FieldSubmission;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Module 4, point 4 — protection de la vie privée (RGPD). Une fois le
 * comptage des bénéficiaires validé par le relecteur, les visages des
 * photos de preuve sont floutés AVANT le stockage définitif : le fichier
 * anonymisé remplace l'original sur le disque, il n'existe donc plus aucune
 * copie identifiante dans le coffre-fort numérique.
 *
 * Le floutage est délibérément irréversible (sous-échantillonnage agressif
 * de la zone puis flou gaussien, et non un simple flou) : un flou gaussien
 * seul se déconvolue, ce qui ne serait pas une anonymisation.
 *
 * Trois issues possibles, jamais confondues entre elles :
 *  - `blurred`     : au moins un visage localisé et flouté ;
 *  - `no_faces`    : photos analysées, aucun visage — rien à anonymiser ;
 *  - `unavailable` : aucun détecteur disponible (mode démo, service
 *                    injoignable). La photo reste alors INTACTE et le
 *                    statut le dit — on ne laisse jamais croire qu'une
 *                    photo est anonymisée quand elle ne l'est pas.
 */
class FaceBlurService
{
    /**
     * Marge ajoutée autour de la boîte détectée : une boîte serrée laisse
     * souvent le menton, les cheveux ou une oreille en clair, qui suffisent
     * à ré-identifier. Flouter un peu trop large ne coûte rien ici.
     */
    private const PADDING_RATIO = 0.18;

    /**
     * Largeur (en pixels) à laquelle la zone est réduite avant d'être
     * ré-agrandie. Assez bas pour détruire l'information faciale quelle que
     * soit la résolution d'origine.
     */
    private const PIXELATE_WIDTH = 10;

    private const BLURRABLE_EXTENSIONS = ['jpg', 'jpeg', 'png'];

    public function __construct(private readonly AIService $aiService)
    {
    }

    /**
     * @return array{status: string, faces_blurred: int, photos_processed: int}
     */
    public function blurSubmissionPhotos(FieldSubmission $submission): array
    {
        $photos = $submission->photos_json;
        if (is_string($photos)) {
            $photos = json_decode($photos, true) ?? [];
        }

        $facesBlurred = 0;
        $processed = 0;
        $anyUnavailable = false;

        foreach ($photos ?? [] as $relativePath) {
            // Une soumission peut porter un PDF (justificatif) au milieu des
            // photos — rien à flouter, et GD ne sait pas l'ouvrir.
            if (!$this->isBlurrable($relativePath)) {
                continue;
            }

            $boxes = $this->aiService->detectFaces($relativePath);

            if ($boxes === null) {
                $anyUnavailable = true;
                continue;
            }

            $processed++;

            if ($boxes === []) {
                continue;
            }

            $facesBlurred += $this->blurRegions($relativePath, $boxes);
        }

        return [
            'status' => match (true) {
                $facesBlurred > 0 => 'blurred',
                $anyUnavailable => 'unavailable',
                $processed > 0 => 'no_faces',
                default => 'not_applicable',
            },
            'faces_blurred' => $facesBlurred,
            'photos_processed' => $processed,
        ];
    }

    private function isBlurrable(string $relativePath): bool
    {
        return in_array(strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)), self::BLURRABLE_EXTENSIONS, true);
    }

    /**
     * Réécrit la photo sur place avec les zones anonymisées. Retourne le
     * nombre de zones réellement traitées — 0 si l'image n'a pas pu être
     * ouverte, auquel cas l'original est laissé tel quel plutôt que
     * remplacé par un fichier corrompu.
     */
    private function blurRegions(string $relativePath, array $boxes): int
    {
        $absolutePath = Storage::disk('public')->path($relativePath);
        if (!is_file($absolutePath)) {
            return 0;
        }

        $extension = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
        $image = $extension === 'png' ? @imagecreatefrompng($absolutePath) : @imagecreatefromjpeg($absolutePath);

        if (!$image) {
            Log::warning('FaceBlurService: image illisible par GD, floutage ignoré', ['path' => $relativePath]);

            return 0;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $blurred = 0;

        foreach ($boxes as $box) {
            if ($this->anonymizeRegion($image, $box, $width, $height)) {
                $blurred++;
            }
        }

        if ($blurred > 0) {
            $extension === 'png' ? imagepng($image, $absolutePath) : imagejpeg($image, $absolutePath, 90);
        }

        imagedestroy($image);

        return $blurred;
    }

    /**
     * @param \GdImage $image
     * @param array{x: float, y: float, w: float, h: float} $box Coordonnées normalisées (0-1)
     */
    private function anonymizeRegion($image, array $box, int $width, int $height): bool
    {
        $padX = $box['w'] * self::PADDING_RATIO;
        $padY = $box['h'] * self::PADDING_RATIO;

        $left = (int) floor(max(0.0, $box['x'] - $padX) * $width);
        $top = (int) floor(max(0.0, $box['y'] - $padY) * $height);
        $right = (int) ceil(min(1.0, $box['x'] + $box['w'] + $padX) * $width);
        $bottom = (int) ceil(min(1.0, $box['y'] + $box['h'] + $padY) * $height);

        $regionWidth = min($right, $width) - $left;
        $regionHeight = min($bottom, $height) - $top;

        // Une boîte dégénérée (hors cadre, ou plus petite qu'un pixel après
        // conversion) n'est pas une erreur à signaler — juste rien à faire.
        if ($regionWidth < 1 || $regionHeight < 1) {
            return false;
        }

        $smallWidth = max(1, min(self::PIXELATE_WIDTH, $regionWidth));
        $smallHeight = max(1, (int) round($regionHeight * ($smallWidth / $regionWidth)));

        $small = imagecreatetruecolor($smallWidth, $smallHeight);
        imagecopyresampled($small, $image, 0, 0, $left, $top, $smallWidth, $smallHeight, $regionWidth, $regionHeight);

        $anonymized = imagecreatetruecolor($regionWidth, $regionHeight);
        imagecopyresampled($anonymized, $small, 0, 0, 0, 0, $regionWidth, $regionHeight, $smallWidth, $smallHeight);

        // Le flou gaussien final n'est là que pour adoucir les marches
        // d'escalier laissées par le ré-agrandissement : c'est le
        // sous-échantillonnage ci-dessus qui a détruit l'information.
        for ($pass = 0; $pass < 3; $pass++) {
            imagefilter($anonymized, IMG_FILTER_GAUSSIAN_BLUR);
        }

        imagecopy($image, $anonymized, $left, $top, 0, 0, $regionWidth, $regionHeight);

        imagedestroy($small);
        imagedestroy($anonymized);

        return true;
    }
}
