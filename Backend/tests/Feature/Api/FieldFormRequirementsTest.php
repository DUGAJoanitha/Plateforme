<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\FieldForm;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Priority 4: a form can require a photo, a GPS position, and/or a
 * signature — submitData must reject an incomplete submission before it
 * ever reaches the database.
 */
class FieldFormRequirementsTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
    }

    public function test_coordinator_can_create_a_form_with_requirement_flags(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $this->agent->id]);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms", [
            'name' => 'Fiche stricte',
            'activity_id' => $activity->id,
            'schema_json' => json_encode(['fields' => []]),
            'requires_photo' => true,
            'requires_gps' => true,
            'requires_signature' => true,
        ])->assertStatus(201)
          ->assertJsonPath('data.requires_photo', true)
          ->assertJsonPath('data.requires_gps', true)
          ->assertJsonPath('data.requires_signature', true);
    }

    public function test_submission_missing_a_required_photo_is_rejected(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'requires_photo' => true]);
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
        ])->assertStatus(422);
    }

    public function test_submission_with_required_photo_present_succeeds(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'requires_photo' => true]);
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
            'photos' => [UploadedFile::fake()->image('proof.jpg')],
        ])->assertStatus(201);
    }

    public function test_submission_missing_required_gps_is_rejected(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'requires_gps' => true]);
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
        ])->assertStatus(422);
    }

    public function test_submission_with_required_gps_present_succeeds(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'requires_gps' => true]);
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
            'gps_lat' => 6.13,
            'gps_lng' => 1.22,
        ])->assertStatus(201);
    }

    public function test_submission_missing_required_signature_is_rejected(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'requires_signature' => true]);
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
        ])->assertStatus(422);
    }

    public function test_submission_with_required_signature_present_succeeds_and_stores_signature_url(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'requires_signature' => true]);
        Sanctum::actingAs($this->agent, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
            'signature' => UploadedFile::fake()->image('signature.png'),
        ]);

        $response->assertStatus(201);
        $this->assertNotNull($response->json('data.signature_url'));
    }

    public function test_form_without_requirement_flags_accepts_a_bare_submission(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
        ])->assertStatus(201);
    }

    public function test_submission_accepts_a_pdf_document_alongside_photos(): void
    {
        // Plan §8.1 — les documents (PDF) sont acceptés dans le champ photos,
        // sans retirer les formats image existants.
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'avec justificatif']),
            'photos' => [
                UploadedFile::fake()->image('photo_terrain.jpg'),
                UploadedFile::fake()->create('rapport.pdf', 100, 'application/pdf'),
            ],
        ])->assertStatus(201)
          ->assertJsonCount(2, 'data.photo_urls');
    }
}
