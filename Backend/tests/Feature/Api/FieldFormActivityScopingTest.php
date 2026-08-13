<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\FieldForm;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A field form is created for one specific activity (chosen from activities
 * already assigned to a field agent) — a coordinator's "gestion des
 * formulaires terrain" workflow. That link is what keeps a form out of every
 * OTHER agent's list: a field_agent only ever sees forms tied to one of
 * their own assigned activities, never a colleague's.
 */
class FieldFormActivityScopingTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
    }

    public function test_storing_a_form_requires_an_activity_from_the_same_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        $foreignActivity = Activity::factory()->create(['project_id' => $otherProject->id]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms", [
            'name' => 'Fiche',
            'activity_id' => $foreignActivity->id,
            'schema_json' => json_encode(['fields' => []]),
        ])->assertStatus(422);
    }

    public function test_field_agent_only_sees_forms_tied_to_their_own_assigned_activity(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);

        $myActivity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);
        $othersActivity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $otherAgent->id]);

        $myForm = FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $myActivity->id, 'name' => 'Mon formulaire']);
        FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $othersActivity->id, 'name' => 'Formulaire du collègue']);

        Sanctum::actingAs($agent, ['*']);
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/field/forms");

        $response->assertStatus(200);
        $names = collect($response->json('data'))->pluck('name')->all();
        $this->assertContains('Mon formulaire', $names);
        $this->assertNotContains('Formulaire du collègue', $names);
        $this->assertSame($myActivity->id, collect($response->json('data'))->firstWhere('id', $myForm->id)['activity_id']);
    }

    public function test_field_agent_assigned_only_via_the_pivot_still_sees_their_forms(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);

        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $otherAgent->id]);
        $activity->assignees()->attach($agent->id);

        FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $activity->id, 'name' => 'Formulaire pivot']);

        Sanctum::actingAs($agent, ['*']);
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/field/forms");

        $response->assertStatus(200);
        $this->assertContains('Formulaire pivot', collect($response->json('data'))->pluck('name')->all());
    }

    public function test_manager_sees_every_form_regardless_of_activity(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $a1 = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);
        $a2 = Activity::factory()->create(['project_id' => $this->project->id]);

        FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $a1->id]);
        FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $a2->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/field/forms");

        $response->assertStatus(200);
        $this->assertCount(2, $response->json('data'));
    }

    public function test_activity_id_query_param_narrows_to_one_activity(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $a1 = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);
        $a2 = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);

        FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $a1->id, 'name' => 'Pour a1']);
        FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $a2->id, 'name' => 'Pour a2']);

        Sanctum::actingAs($agent, ['*']);
        $response = $this->getJson("/api/v1/projects/{$this->project->id}/field/forms?activity_id={$a1->id}");

        $response->assertStatus(200);
        $names = collect($response->json('data'))->pluck('name')->all();
        $this->assertSame(['Pour a1'], $names);
    }

    public function test_agent_cannot_resubmit_an_activity_scoped_form_they_already_submitted(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $activity->id]);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'premiere fois']),
        ])->assertStatus(201);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'deuxieme fois']),
        ])->assertStatus(422);

        $this->assertDatabaseCount('field_submissions', 1);
    }

    public function test_agent_can_resubmit_after_the_previous_submission_was_rejected(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $activity->id]);

        Sanctum::actingAs($agent, ['*']);
        $first = $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'a corriger']),
        ])->json('data.id');

        Sanctum::actingAs($coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$first}/reject", ['reason' => 'Photo illisible'])
            ->assertStatus(200);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'corrige']),
        ])->assertStatus(201);
    }

    /**
     * Plan §G — a form is always tied to one specific activity (its one
     * deliverable) once created through the normal flow, but submitting it
     * no longer closes the activity outright: a clean (fraud-check-passed)
     * submission moves it to 'awaiting_validation' only. Actual closure
     * requires the Responsable S&E's explicit approval
     * (FieldController::validateSubmission(), see the next test).
     */
    public function test_submitting_a_form_marks_its_linked_activity_awaiting_validation(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id, 'status' => 'in_progress']);
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $activity->id]);

        Sanctum::actingAs($agent, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
        ])->assertStatus(201);

        $activity->refresh();
        $this->assertSame('awaiting_validation', $activity->status);
        $this->assertNotSame(100, $activity->progress);

        // The Responsable S&E's explicit approval is what actually closes it.
        $submissionId = $response->json('data.id');
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submissionId}/validate")
            ->assertStatus(200);

        $activity->refresh();
        $this->assertSame('completed', $activity->status);
        $this->assertSame(100, $activity->progress);
    }

    /**
     * Plan §G — a rejection bounces the activity back to work-in-progress
     * instead of leaving it stuck in 'awaiting_validation' forever.
     */
    public function test_rejecting_a_submission_reopens_the_awaiting_activity(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id, 'status' => 'in_progress']);
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $activity->id]);

        Sanctum::actingAs($agent, ['*']);
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
        ])->assertStatus(201);

        $this->assertSame('awaiting_validation', $activity->fresh()->status);

        $submissionId = $response->json('data.id');
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submissionId}/reject", ['reason' => 'Photo illisible'])
            ->assertStatus(200);

        $this->assertSame('in_progress', $activity->fresh()->status);
    }

    /**
     * Plan §G — the blunt toggle/complete endpoints can't be used to bypass
     * an activity sitting in 'awaiting_validation'; only the Responsable
     * S&E's explicit submission approval may close it.
     */
    public function test_toggle_completion_is_rejected_while_awaiting_field_validation(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id, 'status' => 'in_progress']);
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $activity->id]);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
        ])->assertStatus(201);

        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(422);
    }

    /**
     * A flagged submission stays "en attente de vérification" — the linked
     * activity must NOT be auto-completed until a human clears the flag
     * (clear-flag) or the submission is otherwise resolved, since the
     * anti-fraud job runs after submitData() returns and could still flag
     * what looked like a clean submission at request time.
     */
    public function test_submitting_a_form_flagged_for_fraud_does_not_complete_the_activity(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id, 'status' => 'in_progress']);
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $activity->id, 'requires_gps' => true]);

        Sanctum::actingAs($agent, ['*']);
        // Clearly outside the project's default Togo reference zone (lat
        // 6.0-11.2 / lng -0.2-1.8) — Paris coordinates trip checkGpsPlausibility.
        // The response body reflects the submission as it was at dispatch()
        // time ('pending') — ValidateFieldSubmissionEvidenceJob runs
        // synchronously right after (QUEUE_CONNECTION=sync in tests) but
        // updates its own DB row directly, not the controller's in-memory
        // copy, so what actually matters is asserted against fresh state.
        $response = $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
            'gps_lat' => 48.8566,
            'gps_lng' => 2.3522,
        ])->assertStatus(201);

        $submissionId = $response->json('data.id');
        $this->assertDatabaseHas('field_submissions', ['id' => $submissionId, 'status' => 'flagged_fraud']);
        $this->assertSame('in_progress', $activity->fresh()->status);

        // Plan §G — clearing the flag (false positive) is the same outcome
        // as the anti-fraud check passing cleanly the first time: only
        // 'awaiting_validation' now, never a direct completion. The
        // Responsable S&E still has to explicitly validate it.
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submissionId}/clear-flag", [
            'justification' => 'Vérifié sur le terrain, zone de référence mal configurée.',
        ])->assertStatus(200);

        $this->assertSame('awaiting_validation', $activity->fresh()->status);
    }

    public function test_submitting_a_form_never_reactivates_a_cancelled_activity(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id, 'status' => 'cancelled']);
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $activity->id]);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
        ])->assertStatus(201);

        $this->assertSame('cancelled', $activity->fresh()->status);
    }

    public function test_already_submitted_flag_is_reported_in_the_agents_form_list(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);
        $form = FieldForm::factory()->create(['project_id' => $this->project->id, 'activity_id' => $activity->id]);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit", [
            'data_json' => json_encode(['note' => 'x']),
        ])->assertStatus(201);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/field/forms");

        $response->assertStatus(200)->assertJsonPath('data.0.already_submitted_by_me', true);
    }
}
