<?php

namespace Tests\Feature\Api;

use App\Models\FieldForm;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FieldSubmissionTest extends TestCase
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
            'name' => 'Fiche de visite',
            'schema_json' => json_encode(['fields' => []]),
        ]);
    }

    public function test_field_agent_can_submit_data(): void
    {
        $agent = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/field/forms/{$this->form->id}/submit",
            ['data_json' => json_encode(['note' => 'ok']), 'gps_lat' => 6.13, 'gps_lng' => 1.22]
        );

        $response->assertStatus(201);
        $this->assertDatabaseHas('field_submissions', ['form_id' => $this->form->id, 'agent_id' => $agent->id, 'status' => 'pending']);
    }

    /**
     * synced_at was left null here — the ONLY endpoint the mobile app
     * actually submits through — so DashboardController's pending_upload
     * count (whereNull synced_at) counted every submission an agent had
     * ever made, forever, no matter how long ago it was validated. Reaching
     * the server through this request IS what "synced" means.
     */
    public function test_submitting_data_marks_the_submission_as_synced(): void
    {
        $agent = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/field/forms/{$this->form->id}/submit",
            ['data_json' => json_encode(['note' => 'ok'])]
        );

        $response->assertStatus(201);
        $submissionId = $response->json('data.id');
        $this->assertNotNull(\App\Models\FieldSubmission::find($submissionId)->synced_at);
    }

    public function test_cannot_submit_data_for_other_org_project(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);
        $otherForm = FieldForm::create([
            'project_id' => $otherProject->id,
            'name' => 'Other form',
            'schema_json' => json_encode(['fields' => []]),
        ]);
        $agent = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->postJson(
            "/api/v1/projects/{$otherProject->id}/field/forms/{$otherForm->id}/submit",
            ['data_json' => json_encode(['note' => 'x'])]
        )->assertStatus(403);
    }

    public function test_se_manager_can_validate_submission(): void
    {
        $agent = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'field_agent']);
        $seManager = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'se_manager']);

        Sanctum::actingAs($agent, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/field/forms/{$this->form->id}/submit",
            ['data_json' => json_encode(['note' => 'ok'])]
        );
        $submissionId = $submit->json('data.id');

        Sanctum::actingAs($seManager, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submissionId}/validate")
            ->assertStatus(200);

        $this->assertDatabaseHas('field_submissions', ['id' => $submissionId, 'status' => 'validated']);
    }
}
