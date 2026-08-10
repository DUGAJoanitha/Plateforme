<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "KPI Activités & Délais": taux d'exécution, taux de respect des échéances,
 * retard moyen, activités sans mise à jour depuis 14 jours (par projet), et
 * taux de projets à risque (org-wide, dashboard SE-manager).
 */
class ActivityKpisTest extends TestCase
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

    public function test_execution_rate_and_deadline_compliance(): void
    {
        // Completed on time (updated_at defaults to "now", end_date in the future).
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'completed',
            'end_date' => now()->addDay(),
        ]);
        // Completed late: force updated_at after the deadline via a raw update
        // (Eloquent's own timestamp management would otherwise overwrite it).
        $late = Activity::factory()->create([
            'project_id' => $this->project->id,
            'status' => 'completed',
            'end_date' => now()->subDays(5),
        ]);
        \DB::table('activities')->where('id', $late->id)->update(['updated_at' => now()]);
        // Still open, not counted in execution rate's numerator.
        Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress', 'end_date' => now()->addDays(10)]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/activities/kpis")->assertStatus(200)->json('data');

        $this->assertSame(3, $data['total_activities']);
        $this->assertSame(2, $data['completed_activities']);
        $this->assertEquals(66.7, $data['execution_rate']);
        // 1 of the 2 completed activities finished on time.
        $this->assertEquals(50.0, $data['deadline_compliance_rate']);
    }

    public function test_average_delay_and_overdue_count(): void
    {
        Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(10)]);
        Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'blocked', 'end_date' => now()->subDays(20)]);
        // Not overdue.
        Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'pending', 'end_date' => now()->addDays(5)]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/activities/kpis")->assertStatus(200)->json('data');

        $this->assertSame(2, $data['overdue_activities']);
        $this->assertEqualsWithDelta(15.0, $data['avg_delay_days'], 1.0);
    }

    public function test_stale_activities_not_updated_in_14_days(): void
    {
        $stale = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress', 'end_date' => now()->addDays(30)]);
        \DB::table('activities')->where('id', $stale->id)->update(['updated_at' => now()->subDays(20)]);

        $fresh = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress', 'end_date' => now()->addDays(30)]);
        \DB::table('activities')->where('id', $fresh->id)->update(['updated_at' => now()->subDays(3)]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $data = $this->getJson("/api/v1/projects/{$this->project->id}/activities/kpis")->assertStatus(200)->json('data');

        $this->assertSame(1, $data['stale_over_14_days_count']);
    }

    public function test_at_risk_projects_rate_on_se_manager_dashboard(): void
    {
        // This project: a CRITICAL active risk (5x5=25) -> "at risk".
        Risk::factory()->create([
            'project_id' => $this->project->id,
            'probability' => 5,
            'impact' => 5,
            'status' => 'identified',
        ]);
        // A second project with no risk at all -> LOW, not "at risk".
        Project::factory()->create(['org_id' => $this->org->id]);

        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        Sanctum::actingAs($seManager, ['*']);

        $data = $this->getJson('/api/v1/me-officer/dashboard')->assertStatus(200)->json('data');

        // 1 of 2 projects (this project, CRITICAL) is "at risk" (HIGH+CRITICAL).
        $this->assertEquals(50.0, $data['at_risk_projects_rate']);
    }
}
