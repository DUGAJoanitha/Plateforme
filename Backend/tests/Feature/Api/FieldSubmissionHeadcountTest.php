<?php

namespace Tests\Feature\Api;

use App\Jobs\EstimateSubmissionHeadcountJob;
use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A4 — estimation indicative du nombre de personnes sur la photo (vision
 * IA). Mode mock (aucune clé LLM en test) retourne toujours null par
 * design — jamais un chiffre inventé présenté comme une estimation réelle.
 */
class FieldSubmissionHeadcountTest extends TestCase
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

    public function test_submitting_data_with_a_photo_dispatches_a_headcount_job(): void
    {
        Storage::fake('public');
        Queue::fake();
        $agent = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/field/forms/{$this->form->id}/submit",
            [
                'data_json' => json_encode(['note' => 'ok']),
                'photos' => [UploadedFile::fake()->image('formation.jpg')],
            ]
        );

        $response->assertStatus(201);
        Queue::assertPushed(EstimateSubmissionHeadcountJob::class);
    }

    public function test_job_leaves_the_estimate_null_in_mock_mode(): void
    {
        Storage::fake('public');
        $submission = FieldSubmission::factory()->create([
            'form_id' => $this->form->id,
            'photos_json' => ['field-photos/example.jpg'],
        ]);
        Storage::disk('public')->put('field-photos/example.jpg', 'fake-image-content');

        (new EstimateSubmissionHeadcountJob($submission->id))->handle(app(AIService::class));

        $submission->refresh();
        $this->assertNull($submission->photo_headcount_estimate);
        $this->assertNull($submission->photo_headcount_confidence);
    }

    public function test_job_is_a_no_op_without_any_photo(): void
    {
        $submission = FieldSubmission::factory()->create([
            'form_id' => $this->form->id,
            'photos_json' => [],
        ]);

        // Should not throw despite no photo — this asserts the guard clause,
        // not a specific outcome (mock mode already returns null regardless).
        (new EstimateSubmissionHeadcountJob($submission->id))->handle(app(AIService::class));

        $this->assertNull($submission->fresh()->photo_headcount_estimate);
    }

    public function test_job_never_reestimates_an_already_estimated_submission(): void
    {
        $submission = FieldSubmission::factory()->create([
            'form_id' => $this->form->id,
            'photos_json' => ['field-photos/example.jpg'],
            'photo_headcount_estimate' => 12,
            'photo_headcount_confidence' => 'medium',
        ]);

        (new EstimateSubmissionHeadcountJob($submission->id))->handle(app(AIService::class));

        $this->assertSame(12, $submission->fresh()->photo_headcount_estimate);
        $this->assertSame('medium', $submission->fresh()->photo_headcount_confidence);
    }
}
