<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Surfaces the activity_id link on FieldSubmission (already used internally
 * by the duplicate-photo anti-fraud check) in the "fiche d'activité" — before
 * this, the link existed in the database but no screen exposed it.
 */
class ActivityEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private Activity $activity;
    private FieldForm $form;
    private User $coordinator;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $this->agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->activity = Activity::factory()->create(['project_id' => $this->project->id]);
        $this->form = FieldForm::factory()->create(['project_id' => $this->project->id]);
    }

    public function test_a_manager_sees_every_submission_linked_to_the_activity(): void
    {
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        FieldSubmission::factory()->create(['form_id' => $this->form->id, 'activity_id' => $this->activity->id, 'agent_id' => $this->agent->id]);
        FieldSubmission::factory()->create(['form_id' => $this->form->id, 'activity_id' => $this->activity->id, 'agent_id' => $otherAgent->id]);
        // Unrelated submission (different activity) must not leak in.
        FieldSubmission::factory()->create(['form_id' => $this->form->id, 'activity_id' => null]);

        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/evidences");

        $response->assertStatus(200)->assertJsonCount(2, 'data');
        $this->assertNotNull($response->json('data.0.agent.name'));
        $this->assertNotNull($response->json('data.0.form.name'));
    }

    public function test_a_field_agent_only_sees_their_own_submissions_for_the_activity(): void
    {
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        FieldSubmission::factory()->create(['form_id' => $this->form->id, 'activity_id' => $this->activity->id, 'agent_id' => $this->agent->id]);
        FieldSubmission::factory()->create(['form_id' => $this->form->id, 'activity_id' => $this->activity->id, 'agent_id' => $otherAgent->id]);

        Sanctum::actingAs($this->agent, ['*']);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/evidences");

        $response->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($this->agent->id, $response->json('data.0.agent_id'));
    }

    public function test_cannot_access_evidence_of_an_activity_in_another_organisation(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);
        $otherActivity = Activity::factory()->create(['project_id' => $otherProject->id]);

        Sanctum::actingAs($this->coordinator, ['*']);

        $this->getJson("/api/v1/projects/{$otherProject->id}/activities/{$otherActivity->id}/evidences")
            ->assertStatus(403);
    }
}
