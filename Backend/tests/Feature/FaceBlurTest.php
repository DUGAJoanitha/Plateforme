<?php

namespace Tests\Feature;

use App\Jobs\BlurSubmissionFacesJob;
use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use App\Services\FaceBlurService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Module 4, point 4 (RGPD) — floutage automatique des visages une fois le
 * comptage validé, avant le stockage définitif.
 *
 * Le point le plus important tenu ici : quand la détection est indisponible
 * (mode démo, service injoignable), la photo reste INTACTE et le statut le
 * dit — on ne laisse jamais croire qu'une photo est anonymisée quand elle ne
 * l'est pas.
 */
class FaceBlurTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private FieldForm $form;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
        $this->form = FieldForm::create([
            'project_id' => $this->project->id,
            'name' => 'Fiche de formation',
            'schema_json' => json_encode(['fields' => []]),
        ]);
    }

    private function submissionWithPhoto(string $filename = 'atelier.jpg'): FieldSubmission
    {
        $path = "field-submissions/{$filename}";
        Storage::disk('public')->put($path, UploadedFile::fake()->image($filename, 400, 300)->get());

        return FieldSubmission::factory()->create([
            'form_id' => $this->form->id,
            'photos_json' => [$path],
        ]);
    }

    /**
     * Remplace le détecteur par une réponse fixe : ces tests portent sur le
     * floutage lui-même, pas sur la qualité de la détection.
     */
    private function fakeDetector(?array $boxes): void
    {
        $this->mock(AIService::class, function ($mock) use ($boxes) {
            $mock->shouldReceive('detectFaces')->andReturn($boxes);
        });
    }

    public function test_validating_a_submission_dispatches_the_blur_job(): void
    {
        Storage::fake('public');
        Queue::fake();

        $manager = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'se_manager']);
        $submission = $this->submissionWithPhoto();

        Sanctum::actingAs($manager, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/validate")
            ->assertStatus(200);

        Queue::assertPushed(BlurSubmissionFacesJob::class);
    }

    public function test_detected_faces_are_blurred_and_the_file_is_rewritten(): void
    {
        Storage::fake('public');
        $submission = $this->submissionWithPhoto();
        $path = Storage::disk('public')->path('field-submissions/atelier.jpg');
        $before = file_get_contents($path);

        $this->fakeDetector([['x' => 0.25, 'y' => 0.25, 'w' => 0.2, 'h' => 0.2]]);

        (new BlurSubmissionFacesJob($submission->id))->handle(app(FaceBlurService::class));

        $submission->refresh();
        $this->assertSame('blurred', $submission->face_blur_status);
        $this->assertSame(1, $submission->faces_blurred_count);
        $this->assertNotNull($submission->faces_blurred_at);
        $this->assertNotSame($before, file_get_contents($path), 'La photo stockée doit avoir été réécrite anonymisée.');
    }

    public function test_the_blurred_region_actually_loses_its_original_pixels(): void
    {
        Storage::fake('public');
        $submission = $this->submissionWithPhoto();
        $path = Storage::disk('public')->path('field-submissions/atelier.jpg');

        // Motif à fort contraste dans la zone à flouter : un damier de 2px
        // ne survit pas au sous-échantillonnage, alors qu'un simple flou
        // gaussien en laisserait une trace exploitable.
        $image = imagecreatefromjpeg($path);
        $black = imagecolorallocate($image, 0, 0, 0);
        $white = imagecolorallocate($image, 255, 255, 255);
        for ($x = 100; $x < 180; $x++) {
            for ($y = 75; $y < 135; $y++) {
                imagesetpixel($image, $x, $y, (intdiv($x, 2) + intdiv($y, 2)) % 2 === 0 ? $black : $white);
            }
        }
        imagejpeg($image, $path, 100);
        imagedestroy($image);

        $this->fakeDetector([['x' => 0.25, 'y' => 0.25, 'w' => 0.2, 'h' => 0.2]]);
        (new BlurSubmissionFacesJob($submission->id))->handle(app(FaceBlurService::class));

        $blurred = imagecreatefromjpeg($path);
        $extremes = 0;
        for ($x = 110; $x < 170; $x++) {
            for ($y = 85; $y < 125; $y++) {
                $red = (imagecolorat($blurred, $x, $y) >> 16) & 0xFF;
                if ($red < 30 || $red > 225) {
                    $extremes++;
                }
            }
        }
        imagedestroy($blurred);

        $this->assertLessThan(120, $extremes, 'Le damier d\'origine doit avoir été détruit, pas seulement adouci.');
    }

    public function test_an_unavailable_detector_leaves_the_photo_untouched_and_says_so(): void
    {
        Storage::fake('public');
        $submission = $this->submissionWithPhoto();
        $path = Storage::disk('public')->path('field-submissions/atelier.jpg');
        $before = file_get_contents($path);

        $this->fakeDetector(null);

        (new BlurSubmissionFacesJob($submission->id))->handle(app(FaceBlurService::class));

        $submission->refresh();
        $this->assertSame('unavailable', $submission->face_blur_status);
        $this->assertSame(0, $submission->faces_blurred_count);
        $this->assertSame($before, file_get_contents($path));
    }

    public function test_a_photo_without_faces_is_left_as_is(): void
    {
        Storage::fake('public');
        $submission = $this->submissionWithPhoto();
        $path = Storage::disk('public')->path('field-submissions/atelier.jpg');
        $before = file_get_contents($path);

        $this->fakeDetector([]);

        (new BlurSubmissionFacesJob($submission->id))->handle(app(FaceBlurService::class));

        $submission->refresh();
        $this->assertSame('no_faces', $submission->face_blur_status);
        $this->assertSame($before, file_get_contents($path));
    }

    public function test_a_pdf_attachment_is_never_handed_to_the_image_pipeline(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('field-submissions/facture.pdf', '%PDF-1.4 fake');
        $submission = FieldSubmission::factory()->create([
            'form_id' => $this->form->id,
            'photos_json' => ['field-submissions/facture.pdf'],
        ]);

        $this->fakeDetector([['x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.2]]);

        (new BlurSubmissionFacesJob($submission->id))->handle(app(FaceBlurService::class));

        $this->assertSame('not_applicable', $submission->fresh()->face_blur_status);
        $this->assertSame('%PDF-1.4 fake', Storage::disk('public')->get('field-submissions/facture.pdf'));
    }

    public function test_an_already_blurred_submission_is_never_processed_twice(): void
    {
        Storage::fake('public');
        $submission = $this->submissionWithPhoto();
        $submission->update(['face_blur_status' => 'blurred', 'faces_blurred_count' => 2]);
        $path = Storage::disk('public')->path('field-submissions/atelier.jpg');
        $before = file_get_contents($path);

        $this->fakeDetector([['x' => 0.25, 'y' => 0.25, 'w' => 0.2, 'h' => 0.2]]);

        (new BlurSubmissionFacesJob($submission->id))->handle(app(FaceBlurService::class));

        $this->assertSame(2, $submission->fresh()->faces_blurred_count);
        $this->assertSame($before, file_get_contents($path));
    }

    /**
     * Un détecteur peut renvoyer une boîte qui déborde du cadre (visage
     * coupé au bord de la photo). Elle doit être rognée au cadre et floutée
     * quand même, jamais faire planter GD ni corrompre le fichier.
     */
    public function test_a_box_overflowing_the_frame_is_clipped_not_fatal(): void
    {
        Storage::fake('public');
        $submission = $this->submissionWithPhoto();
        $path = Storage::disk('public')->path('field-submissions/atelier.jpg');

        $this->fakeDetector([['x' => 0.95, 'y' => 0.95, 'w' => 0.3, 'h' => 0.3]]);

        (new BlurSubmissionFacesJob($submission->id))->handle(app(FaceBlurService::class));

        $this->assertSame('blurred', $submission->fresh()->face_blur_status);
        $this->assertNotFalse(@imagecreatefromjpeg($path), 'Le fichier réécrit doit rester une image JPEG valide.');
    }
}
