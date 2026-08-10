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
 * The flagged-submissions manual review screen (Frontend/app/pages/field/
 * review.vue) — a dedicated project-wide listing endpoint
 * (GET /v1/projects/{project}/field/submissions) distinct from the
 * form-scoped, field_agent-visible getSubmissions(), plus the review
 * actions it exposes (clear-flag, reject) which already existed.
 */
class FieldSubmissionReviewTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private FieldForm $form;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $this->agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function flaggedSubmission(): FieldSubmission
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $this->agent->id]);

        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'activity_id' => $activity->id,
            'data_json' => json_encode(['note' => 'x']),
            'gps_lat' => 48.8566,
            'gps_lng' => 2.3522,
            'photos_json' => json_encode(['field-submissions/a.jpg']),
            'status' => 'flagged_fraud',
        ]);

        $submission->fraudCheckResults()->create([
            'check_type' => 'gps_out_of_bounds',
            'result' => 'flagged',
            'details_json' => ['message' => 'GPS hors zone de référence du projet.'],
        ]);

        return $submission;
    }

    // ── listing ──────────────────────────────────────────────────────────

    public function test_se_manager_can_list_flagged_submissions_with_fraud_check_details(): void
    {
        $submission = $this->flaggedSubmission();
        FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'y']),
            'status' => 'pending',
        ]);

        $this->loginAs('se_manager');

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/field/submissions?status=flagged_fraud");

        $response->assertStatus(200)->assertJsonCount(1, 'data.data');
        $row = $response->json('data.data.0');
        $this->assertSame($submission->id, $row['id']);
        $this->assertSame('flagged_fraud', $row['status']);
        $this->assertCount(1, $row['fraud_check_results']);
        $this->assertSame('gps_out_of_bounds', $row['fraud_check_results'][0]['check_type']);
        $this->assertSame('GPS hors zone de référence du projet.', $row['fraud_check_results'][0]['details_json']['message']);
        $this->assertNotEmpty($row['photo_urls']);
        $this->assertSame($this->agent->id, $row['agent']['id']);
    }

    public function test_coordinator_and_super_admin_can_also_list_flagged_submissions(): void
    {
        $this->flaggedSubmission();

        foreach (['coordinator', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/projects/{$this->project->id}/field/submissions?status=flagged_fraud")
                ->assertStatus(200)
                ->assertJsonCount(1, 'data.data');
        }
    }

    public function test_field_agent_cannot_list_project_wide_submissions(): void
    {
        $this->flaggedSubmission();
        Sanctum::actingAs($this->agent, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/field/submissions")->assertStatus(403);
    }

    public function test_accountant_and_partner_cannot_list_project_wide_submissions(): void
    {
        $this->flaggedSubmission();

        foreach (['accountant', 'partner'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/projects/{$this->project->id}/field/submissions")->assertStatus(403);
        }
    }

    // ── show (single submission detail) ─────────────────────────────────

    /**
     * The mobile dashboard's "Dernières soumissions" list opens this same
     * detail endpoint read-only — an agent must be able to see what they
     * actually submitted (answers/photos/status), not just a list row.
     */
    public function test_field_agent_can_view_their_own_submission(): void
    {
        $submission = $this->flaggedSubmission();
        Sanctum::actingAs($this->agent, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $submission->id);
    }

    public function test_field_agent_cannot_view_another_agents_submission(): void
    {
        $submission = $this->flaggedSubmission();
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($otherAgent, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}")
            ->assertStatus(403);
    }

    public function test_se_manager_can_view_any_submission(): void
    {
        $submission = $this->flaggedSubmission();
        $this->loginAs('se_manager');

        $this->getJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}")
            ->assertStatus(200);
    }

    // ── review actions (already existed — locked in from this screen's angle) ─

    public function test_se_manager_can_clear_a_flag_with_a_valid_justification(): void
    {
        $submission = $this->flaggedSubmission();
        $this->loginAs('se_manager');

        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/clear-flag", [
            'justification' => 'Vérifié sur le terrain, fausse alerte confirmée.',
        ])->assertStatus(200);

        $this->assertSame('pending', $submission->fresh()->status);
    }

    public function test_clearing_a_flag_rejects_a_too_short_justification(): void
    {
        $submission = $this->flaggedSubmission();
        $this->loginAs('coordinator');

        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/clear-flag", [
            'justification' => 'court',
        ])->assertStatus(422);

        $this->assertSame('flagged_fraud', $submission->fresh()->status);
    }

    public function test_field_agent_cannot_clear_a_flag(): void
    {
        $submission = $this->flaggedSubmission();
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/clear-flag", [
            'justification' => 'Une justification suffisamment longue.',
        ])->assertStatus(403);
    }

    public function test_coordinator_can_reject_a_flagged_submission_definitively(): void
    {
        $submission = $this->flaggedSubmission();
        $this->loginAs('coordinator');

        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/reject", [
            'reason' => 'Fraude confirmée après vérification terrain.',
        ])->assertStatus(200);

        $this->assertSame('rejected', $submission->fresh()->status);
    }

    public function test_field_agent_cannot_reject_a_submission(): void
    {
        $submission = $this->flaggedSubmission();
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/reject", [
            'reason' => 'x',
        ])->assertStatus(403);
    }
}
