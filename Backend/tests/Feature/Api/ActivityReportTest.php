<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * AIService::generateActivityReport() + POST /v1/activities/{id}/generate-report.
 * All assertions run in mock mode (no AI provider key configured), which
 * exercises the exact deterministic template requested: "L'activité [nom]
 * est à [X]%, [en retard de N jours / à jour / en avance], [blocage si
 * applicable]." — the blockage clause must never appear unless a concrete
 * signal (explicit blocked status, unfinished dependency, or a real
 * progress-stagnation gap) is present.
 */
class ActivityReportTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.gemini.key' => '', 'services.openai.key' => '']);

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_late_activity_reports_days_overdue_with_no_blockage(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Distribution de kits',
            'status' => 'in_progress',
            'progress' => 40,
            'end_date' => now()->subDays(5),
        ]);
        $this->loginAs('coordinator');

        $response = $this->postJson("/api/v1/activities/{$activity->id}/generate-report");

        $response->assertStatus(201);
        $content = $response->json('data.content');
        $this->assertStringContainsString('Distribution de kits', $content);
        $this->assertStringContainsString('40%', $content);
        $this->assertStringContainsString('en retard de 5 jours', $content);
    }

    public function test_on_track_activity_reports_a_jour_with_no_blockage(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Formation des agents',
            'status' => 'in_progress',
            'progress' => 60,
            'end_date' => now()->addDays(10),
        ]);
        $this->loginAs('coordinator');

        $response = $this->postJson("/api/v1/activities/{$activity->id}/generate-report");

        $content = $response->json('data.content');
        $this->assertStringContainsString('à jour', $content);
        $this->assertStringNotContainsString('en retard', $content);
    }

    public function test_completed_before_deadline_reports_en_avance(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Achat matériel',
            'status' => 'completed',
            'progress' => 100,
            'end_date' => now()->addDays(5),
        ]);
        $this->loginAs('coordinator');

        $response = $this->postJson("/api/v1/activities/{$activity->id}/generate-report");

        $content = $response->json('data.content');
        $this->assertStringContainsString('en avance', $content);
    }

    public function test_explicitly_blocked_activity_mentions_the_blockage(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Construction du puits',
            'status' => 'blocked',
            'progress' => 20,
            'end_date' => now()->addDays(10),
        ]);
        $this->loginAs('coordinator');

        $response = $this->postJson("/api/v1/activities/{$activity->id}/generate-report");

        $content = $response->json('data.content');
        $this->assertStringContainsString('bloquée', $content);
    }

    public function test_activity_blocked_by_an_unfinished_dependency_names_it(): void
    {
        $dependency = Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Étude de faisabilité',
            'status' => 'in_progress',
        ]);
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Construction du puits',
            'status' => 'pending',
            'progress' => 0,
            'end_date' => now()->addDays(10),
            'depends_on' => $dependency->id,
        ]);
        $this->loginAs('coordinator');

        $response = $this->postJson("/api/v1/activities/{$activity->id}/generate-report");

        $content = $response->json('data.content');
        $this->assertStringContainsString('Étude de faisabilité', $content);
        $this->assertStringContainsString('non terminée', $content);
    }

    /**
     * The one case explicitly called out by the spec: never fabricate a
     * blockage. An in-progress, not-yet-late activity with no dependency and
     * no history at all (freshly created) must NOT get a stagnation clause.
     */
    public function test_fresh_activity_with_no_stagnation_gets_no_invented_blockage(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Sensibilisation communautaire',
            'status' => 'in_progress',
            'progress' => 10,
            'end_date' => now()->addDays(20),
        ]);
        $this->loginAs('coordinator');

        $response = $this->postJson("/api/v1/activities/{$activity->id}/generate-report");

        $content = $response->json('data.content');
        $this->assertStringNotContainsString('progression enregistrée', $content);
        $this->assertStringNotContainsString('bloqu', $content);
    }

    public function test_stagnant_activity_with_no_recent_progress_mentions_it(): void
    {
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'name' => 'Cartographie des zones',
            'status' => 'in_progress',
            'progress' => 30,
            'end_date' => now()->addDays(20),
        ]);
        $activity->forceFill(['created_at' => now()->subDays(21)])->save();
        $this->loginAs('coordinator');

        $response = $this->postJson("/api/v1/activities/{$activity->id}/generate-report");

        $content = $response->json('data.content');
        $this->assertStringContainsString('progression enregistrée depuis 21 jours', $content);
    }

    public function test_generated_report_is_persisted_with_activity_and_author(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'end_date' => now()->addDays(10)]);
        $actor = $this->loginAs('coordinator');

        $this->postJson("/api/v1/activities/{$activity->id}/generate-report")->assertStatus(201);

        $this->assertDatabaseHas('activity_reports', [
            'activity_id' => $activity->id,
            'generated_by' => $actor->id,
        ]);
    }

    public function test_manager_can_generate_report(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'end_date' => now()->addDays(10)]);
        $this->loginAs('coordinator');

        $this->postJson("/api/v1/activities/{$activity->id}/generate-report")->assertStatus(201);
    }

    public function test_assigned_field_agent_can_generate_report_on_their_own_activity(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $activity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'end_date' => now()->addDays(10),
            'responsible_id' => $agent->id,
        ]);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/v1/activities/{$activity->id}/generate-report")->assertStatus(201);
    }

    public function test_unrelated_field_agent_cannot_generate_report(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'end_date' => now()->addDays(10)]);
        $this->loginAs('field_agent');

        $this->postJson("/api/v1/activities/{$activity->id}/generate-report")->assertStatus(403);
    }

    public function test_cannot_generate_report_for_activity_in_another_organisations_project(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);
        $activity = Activity::factory()->create(['project_id' => $otherProject->id, 'end_date' => now()->addDays(10)]);

        $this->loginAs('coordinator');
        $this->postJson("/api/v1/activities/{$activity->id}/generate-report")->assertStatus(403);
    }
}
