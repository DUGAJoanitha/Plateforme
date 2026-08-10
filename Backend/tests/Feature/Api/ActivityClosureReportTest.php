<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\ActivityReport;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Priorité 1 of the activity-tracking additions: an automatic "closure"
 * report, distinct from the existing on-demand narrative report
 * (ActivityController::generateReport, type='on_demand' by default) —
 * fires once, the moment an activity's status actually becomes
 * 'completed' (see Activity::generateClosureReport(), called from
 * booted()'s updated hook).
 */
class ActivityClosureReportTest extends TestCase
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

    public function test_toggling_to_completed_generates_a_closure_report(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'in_progress',
        ]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")
            ->assertStatus(200);

        $this->assertDatabaseHas('activity_reports', [
            'activity_id' => $activity->id,
            'type' => 'closure',
        ]);
    }

    public function test_goals_endpoint_exposes_the_closure_report_for_the_project_page(): void
    {
        $user = $this->loginAs('coordinator');
        $goal = \App\Models\Goal::factory()->create(['project_id' => $this->project->id]);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'goal_id' => $goal->id, 'status' => 'in_progress']);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion");

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/goals");
        $goalData = collect($response->json('data'))->firstWhere('id', $goal->id);
        $activityData = collect($goalData['activities'])->firstWhere('id', $activity->id);

        $this->assertNotEmpty($activityData['reports']);
        $this->assertSame('closure', $activityData['reports'][0]['type']);
    }

    public function test_manual_status_update_to_completed_also_generates_a_closure_report(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'in_progress',
        ]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}", [
            'status' => 'completed',
        ])->assertStatus(200);

        $this->assertDatabaseHas('activity_reports', [
            'activity_id' => $activity->id,
            'type' => 'closure',
        ]);
    }

    public function test_on_demand_report_generation_still_defaults_to_on_demand_type(): void
    {
        $coordinator = $this->loginAs('coordinator');
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);

        $this->postJson("/api/v1/activities/{$activity->id}/generate-report")->assertStatus(201);

        $this->assertDatabaseHas('activity_reports', [
            'activity_id' => $activity->id,
            'type' => 'on_demand',
            'generated_by' => $coordinator->id,
        ]);
    }

    public function test_completing_blocking_and_recompleting_does_not_duplicate_the_closure_report(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'in_progress',
        ]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")->assertStatus(200);
        $firstReport = ActivityReport::where('activity_id', $activity->id)->where('type', 'closure')->first();

        // Back to in_progress, then completed again.
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")->assertStatus(200);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")->assertStatus(200);

        $this->assertSame(1, ActivityReport::where('activity_id', $activity->id)->where('type', 'closure')->count());

        $secondReport = ActivityReport::where('activity_id', $activity->id)->where('type', 'closure')->first();
        $this->assertSame($firstReport->id, $secondReport->id);
    }

    public function test_regenerating_the_closure_report_preserves_existing_manual_notes(): void
    {
        $coordinator = $this->loginAs('coordinator');
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'in_progress',
        ]);

        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")->assertStatus(200);
        $report = ActivityReport::where('activity_id', $activity->id)->where('type', 'closure')->first();

        $this->putJson("/api/v1/activity-reports/{$report->id}/notes", [
            'manual_notes' => 'Livraison confirmée sur le terrain.',
        ])->assertStatus(200);

        // Back to in_progress, then completed again — regenerates the same row.
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")->assertStatus(200);
        $this->putJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/toggle-completion")->assertStatus(200);

        $this->assertSame('Livraison confirmée sur le terrain.', $report->fresh()->manual_notes);
    }

    // ── manual notes: permissions ────────────────────────────────────────

    public function test_manager_can_add_manual_notes_to_a_report(): void
    {
        $this->loginAs('coordinator');
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);
        $report = ActivityReport::create([
            'activity_id' => $activity->id,
            'type' => 'closure',
            'content' => 'Résumé automatique.',
            'generated_at' => now(),
        ]);

        $this->putJson("/api/v1/activity-reports/{$report->id}/notes", [
            'manual_notes' => 'Observation complémentaire du coordinateur.',
        ])->assertStatus(200)->assertJsonPath('data.manual_notes', 'Observation complémentaire du coordinateur.');
    }

    public function test_assignee_can_add_manual_notes_to_a_report(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $agent->id]);
        $report = ActivityReport::create([
            'activity_id' => $activity->id,
            'type' => 'closure',
            'content' => 'Résumé automatique.',
            'generated_at' => now(),
        ]);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/activity-reports/{$report->id}/notes", [
            'manual_notes' => 'Note de terrain.',
        ])->assertStatus(200);
    }

    public function test_unassigned_field_agent_cannot_add_manual_notes(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);
        $report = ActivityReport::create([
            'activity_id' => $activity->id,
            'type' => 'closure',
            'content' => 'Résumé automatique.',
            'generated_at' => now(),
        ]);

        Sanctum::actingAs($agent, ['*']);
        $this->putJson("/api/v1/activity-reports/{$report->id}/notes", [
            'manual_notes' => 'Tentative non autorisée.',
        ])->assertStatus(403);
    }
}
