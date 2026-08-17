<?php

namespace Tests\Feature;

use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Module 4, point 2 — le comptage des bénéficiaires et la localisation des
 * visages passent par un microservice de détection d'objets (YOLOv8) dès
 * qu'il est configuré, avec repli sur le modèle de vision généraliste.
 *
 * Ces tests portent sur le contrat et sur la dégradation : un détecteur
 * absent ou en panne ne doit jamais produire un chiffre inventé ni faire
 * échouer quoi que ce soit — il doit produire « je ne sais pas ».
 */
class VisionObjectDetectorTest extends TestCase
{
    use RefreshDatabase;

    private function storePhoto(): string
    {
        Storage::fake('public');
        $path = 'field-submissions/atelier.jpg';
        Storage::disk('public')->put($path, UploadedFile::fake()->image('atelier.jpg', 200, 150)->get());

        return $path;
    }

    private function withDetector(array $response, int $status = 200): void
    {
        config(['services.vision.detector_url' => 'http://yolo.test/detect']);
        Http::fake(['yolo.test/*' => Http::response($response, $status)]);
    }

    public function test_the_detector_supplies_the_headcount_when_configured(): void
    {
        $path = $this->storePhoto();
        $this->withDetector(['persons' => 7]);

        $result = app(AIService::class)->estimateHeadcount($path);

        $this->assertSame(7, $result['count']);
        $this->assertSame('high', $result['confidence']);
    }

    /**
     * Les paliers de confiance doivent dire la même chose quelle que soit la
     * source du chiffre : au-delà de 30 personnes, un comptage sur photo
     * n'est plus fiable, détecteur dédié ou non.
     */
    public function test_a_large_crowd_is_reported_as_low_confidence(): void
    {
        $path = $this->storePhoto();
        $this->withDetector(['persons' => 120]);

        $this->assertSame('low', app(AIService::class)->estimateHeadcount($path)['confidence']);
    }

    public function test_a_failing_detector_degrades_to_no_estimate_rather_than_a_guess(): void
    {
        $path = $this->storePhoto();
        $this->withDetector(['error' => 'model not loaded'], 503);

        // Aucune clé LLM en test : sans détecteur exploitable, la seule
        // réponse honnête est l'absence d'estimation.
        $this->assertNull(app(AIService::class)->estimateHeadcount($path));
    }

    public function test_face_boxes_come_from_the_detector_and_are_clamped(): void
    {
        $path = $this->storePhoto();
        $this->withDetector(['faces' => [
            ['x' => 0.1, 'y' => 0.2, 'w' => 0.05, 'h' => 0.07],
            ['x' => -0.4, 'y' => 1.8, 'w' => 0.2, 'h' => 0.2],
            ['x' => 0.3, 'y' => 0.3, 'w' => 0, 'h' => 0.1],
            ['x' => 'nope', 'y' => 0.1, 'w' => 0.1, 'h' => 0.1],
        ]]);

        $boxes = app(AIService::class)->detectFaces($path);

        // La boîte de largeur nulle et celle aux coordonnées non numériques
        // sont écartées ; celle qui déborde est ramenée dans [0,1].
        $this->assertCount(2, $boxes);
        $this->assertSame(0.1, $boxes[0]['x']);
        $this->assertSame(0.0, $boxes[1]['x']);
        $this->assertSame(1.0, $boxes[1]['y']);
    }

    public function test_an_empty_face_list_means_analysed_not_unavailable(): void
    {
        $path = $this->storePhoto();
        $this->withDetector(['faces' => []]);

        $this->assertSame([], app(AIService::class)->detectFaces($path));
    }

    public function test_no_detector_and_no_llm_reports_unavailable(): void
    {
        $path = $this->storePhoto();

        $this->assertNull(app(AIService::class)->detectFaces($path));
        $this->assertNull(app(AIService::class)->estimateHeadcount($path));
    }

    public function test_a_missing_file_is_never_sent_to_the_detector(): void
    {
        Storage::fake('public');
        $this->withDetector(['persons' => 7]);

        $this->assertNull(app(AIService::class)->estimateHeadcount('field-submissions/absent.jpg'));
        Http::assertNothingSent();
    }

    public function test_the_status_endpoint_reports_whether_a_detector_is_configured(): void
    {
        $this->assertFalse(app(AIService::class)->status()['object_detector']);

        config(['services.vision.detector_url' => 'http://yolo.test/detect']);
        $this->assertTrue(app(AIService::class)->status()['object_detector']);
    }
}
