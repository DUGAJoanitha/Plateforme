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
 * Locks in FieldFormPolicy/FieldSubmissionPolicy — the field-collection module
 * is the most security-critical audited so far: submitData must be reachable
 * by field_agent ONLY (no exceptions, not even coordinator/super_admin), and
 * every read endpoint must never leak another agent's raw submissions.
 */
class FieldPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    // ── storeForm ────────────────────────────────────────────────────────

    public function test_coordinator_se_manager_and_super_admin_can_store_form(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);

        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/field/forms", [
                'name' => 'Fiche de visite',
                'activity_id' => $activity->id,
                'schema_json' => json_encode(['fields' => []]),
            ])->assertStatus(201);
        }
    }

    public function test_field_agent_cannot_store_form(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);

        $this->loginAs('field_agent');
        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms", [
            'name' => 'x', 'activity_id' => $activity->id, 'schema_json' => json_encode(['fields' => []]),
        ])->assertStatus(403);
    }

    public function test_accountant_and_partner_cannot_store_form(): void
    {
        foreach (['accountant', 'partner'] as $role) {
            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/field/forms", [
                'name' => 'x', 'schema_json' => json_encode(['fields' => []]),
            ])->assertStatus(403);
        }
    }

    // ── listForms / showForm ────────────────────────────────────────────

    public function test_coordinator_se_manager_and_super_admin_can_list_and_show_forms(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);

        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/projects/{$this->project->id}/field/forms")->assertStatus(200);
            $this->getJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}")->assertStatus(200);
        }
    }

    public function test_field_agent_with_assigned_activity_can_list_and_show_forms(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);

        Sanctum::actingAs($agent, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/field/forms")->assertStatus(200);
        $this->getJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}")->assertStatus(200);
    }

    public function test_field_agent_without_any_assigned_activity_cannot_list_or_show_forms(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $this->loginAs('field_agent');

        $this->getJson("/api/v1/projects/{$this->project->id}/field/forms")->assertStatus(403);
        $this->getJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}")->assertStatus(403);
    }

    public function test_accountant_and_partner_cannot_list_or_show_forms(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);

        foreach (['accountant', 'partner'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/projects/{$this->project->id}/field/forms")->assertStatus(403);
            $this->getJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}")->assertStatus(403);
        }
    }

    // ── submitData: field_agent-only, no exceptions ─────────────────────

    public function test_field_agent_can_submit_data(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $this->loginAs('field_agent');

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'ok']),
        ])->assertStatus(201);
    }

    public function test_coordinator_se_manager_super_admin_accountant_and_partner_cannot_submit_data(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);

        foreach (['coordinator', 'se_manager', 'super_admin', 'accountant', 'partner'] as $role) {
            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
                'data_json' => json_encode(['note' => 'x']),
            ])->assertStatus(403);
        }
    }

    public function test_field_agent_cannot_submit_data_against_an_activity_not_assigned_to_them(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $otherAgent->id]);

        $this->loginAs('field_agent');
        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
            'activity_id' => $activity->id,
        ])->assertStatus(403);
    }

    public function test_field_agent_can_submit_data_against_their_own_activity(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
            'activity_id' => $activity->id,
        ])->assertStatus(201);
    }

    /**
     * "Mon travail" (MyWorkController::tasks()) surfaces an activity to an
     * agent who is either responsible_id OR a activity_user pivot assignee —
     * submitData() must accept the same set, or the mobile app's "Activité
     * assignée" picker would show an activity the agent is then 403'd on.
     */
    public function test_field_agent_can_submit_data_against_an_activity_they_are_only_a_pivot_assignee_of(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $otherAgent->id]);
        $activity->assignees()->attach($agent->id);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
            'activity_id' => $activity->id,
        ])->assertStatus(201);
    }

    // ── getSubmissions: full read vs field_agent scoped to own rows ─────

    public function test_coordinator_se_manager_and_super_admin_see_all_submissions(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        FieldSubmission::factory()->count(3)->create(['form_id' => $form->id]);

        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submissions")
                ->assertStatus(200)
                ->assertJsonCount(3, 'data.data');
        }
    }

    public function test_field_agent_only_sees_their_own_submissions_even_when_requesting_another_agents(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);

        FieldSubmission::factory()->create(['form_id' => $form->id, 'agent_id' => $agent->id]);
        FieldSubmission::factory()->create(['form_id' => $form->id, 'agent_id' => $otherAgent->id]);

        Sanctum::actingAs($agent, ['*']);
        // Even trying to spoof the client-side agent_id filter, only their own row comes back.
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submissions?agent_id={$otherAgent->id}");
        $response->assertStatus(200)->assertJsonCount(1, 'data.data');
        $this->assertSame($agent->id, $response->json('data.data.0.agent_id'));
    }

    public function test_accountant_and_partner_cannot_read_submissions(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);

        foreach (['accountant', 'partner'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submissions")->assertStatus(403);
        }
    }

    // ── getLocationData ──────────────────────────────────────────────────

    public function test_field_agent_only_sees_their_own_points_on_the_map(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);

        FieldSubmission::factory()->create(['form_id' => $form->id, 'agent_id' => $agent->id, 'gps_lat' => 6.1, 'gps_lng' => 1.2]);
        FieldSubmission::factory()->create(['form_id' => $form->id, 'agent_id' => $otherAgent->id, 'gps_lat' => 6.2, 'gps_lng' => 1.3]);

        Sanctum::actingAs($agent, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/field/map-data")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_accountant_and_partner_cannot_read_map_data(): void
    {
        foreach (['accountant', 'partner'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/projects/{$this->project->id}/field/map-data")->assertStatus(403);
        }
    }

    // ── rejectSubmission: exact same rule as validateSubmission ─────────

    public function test_coordinator_se_manager_and_super_admin_can_reject_submission(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
            $submission = FieldSubmission::factory()->create(['form_id' => $form->id, 'status' => 'pending']);

            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/reject", [
                'reason' => 'Données incohérentes',
            ])->assertStatus(200);
        }
    }

    public function test_field_agent_accountant_and_partner_cannot_reject_submission(): void
    {
        foreach (['field_agent', 'accountant', 'partner'] as $role) {
            $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
            $submission = FieldSubmission::factory()->create(['form_id' => $form->id, 'status' => 'pending']);

            $this->loginAs($role);
            $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/reject", [
                'reason' => 'x',
            ])->assertStatus(403);
        }
    }

    // ── syncBatch: field_agent-only + strict cross-org boundary ─────────

    public function test_field_agent_can_sync_batch_against_their_own_organisations_form(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $this->loginAs('field_agent');

        $this->postJson('/api/v1/field/sync-batch', [
            'submissions' => [
                ['form_id' => $form->id, 'data_json' => json_encode(['note' => 'x'])],
            ],
        ])->assertStatus(200)->assertJsonPath('synced_count', 1);
    }

    public function test_non_field_agent_cannot_sync_batch(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);

        foreach (['coordinator', 'se_manager', 'super_admin', 'accountant', 'partner'] as $role) {
            $this->loginAs($role);
            $this->postJson('/api/v1/field/sync-batch', [
                'submissions' => [
                    ['form_id' => $form->id, 'data_json' => json_encode(['note' => 'x'])],
                ],
            ])->assertStatus(403);
        }
    }

    public function test_field_agent_cannot_sync_batch_against_another_organisations_form(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);
        $otherForm = FieldForm::factory()->create(['project_id' => $otherProject->id]);

        $this->loginAs('field_agent');
        $this->postJson('/api/v1/field/sync-batch', [
            'submissions' => [
                ['form_id' => $otherForm->id, 'data_json' => json_encode(['note' => 'x'])],
            ],
        ])->assertStatus(403);
    }

    public function test_field_agent_cannot_sync_batch_with_an_activity_not_assigned_to_them(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $otherAgent->id]);

        $this->loginAs('field_agent');
        $this->postJson('/api/v1/field/sync-batch', [
            'submissions' => [
                ['form_id' => $form->id, 'data_json' => json_encode(['note' => 'x']), 'activity_id' => $activity->id],
            ],
        ])->assertStatus(403);
    }

    public function test_field_agent_can_sync_batch_against_an_activity_they_are_only_a_pivot_assignee_of(): void
    {
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $otherAgent->id]);
        $activity->assignees()->attach($agent->id);

        Sanctum::actingAs($agent, ['*']);
        $response = $this->postJson('/api/v1/field/sync-batch', [
            'submissions' => [
                ['form_id' => $form->id, 'data_json' => json_encode(['note' => 'x']), 'activity_id' => $activity->id],
            ],
        ]);

        $response->assertStatus(200)->assertJsonPath('synced_count', 1);
    }
}
