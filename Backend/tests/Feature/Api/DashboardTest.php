<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\BudgetLine;
use App\Models\Expense;
use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Organisation $otherOrg;
    private Project $project;
    private Project $otherOrgProject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->otherOrg = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->otherOrgProject = Project::factory()->create(['org_id' => $this->otherOrg->id]);
    }

    /**
     * Mono-organisation correction: the super_admin dashboard no longer
     * reports an organisation count or a cross-org "most active" ranking
     * (both meaningless with a single tenant) — instead, active-project and
     * active-user counts, which are actually useful in this context.
     */
    public function test_super_admin_dashboard_reports_active_projects_and_users(): void
    {
        // ProjectFactory assigns a random status by default — pin both
        // setUp()-created projects explicitly so this test's counts are
        // deterministic rather than occasionally flaky.
        $this->project->update(['status' => 'planning']);
        $this->otherOrgProject->update(['status' => 'planning']);
        Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        User::factory()->create(['org_id' => $this->org->id, 'is_active' => false]);

        $admin = User::factory()->create(['org_id' => $this->org->id, 'role' => 'super_admin']);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/v1/admin/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data.projects.total', 3)
            ->assertJsonPath('data.projects.active_total', 1)
            ->assertJsonStructure(['data' => ['users', 'projects', 'system_alerts', 'recent_audit_logs', 'usage_stats']]);

        // 3 seeded users above + the acting admin, minus the one deactivated.
        $this->assertSame($response->json('data.users.total') - 1, $response->json('data.users.active_total'));
        $this->assertArrayNotHasKey('organisations', $response->json('data'));
        $this->assertArrayNotHasKey('most_active_organisations', $response->json('data.usage_stats'));
    }

    public function test_non_super_admin_cannot_access_admin_dashboard(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->getJson('/api/v1/admin/dashboard')->assertStatus(403);
    }

    public function test_coordinator_dashboard_scoped_to_own_organisation(): void
    {
        Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'in_progress']);
        Activity::factory()->create(['project_id' => $this->otherOrgProject->id, 'status' => 'in_progress']);
        KPI::factory()->create(['project_id' => $this->project->id]);

        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $response = $this->getJson('/api/v1/coordinator/dashboard')->assertStatus(200);

        $projectIds = collect($response->json('data.projects'))->pluck('id');
        $this->assertTrue($projectIds->contains($this->project->id));
        $this->assertFalse($projectIds->contains($this->otherOrgProject->id));
    }

    public function test_field_agent_dashboard_only_shows_own_activities(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $otherAgent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);

        $myActivity = Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $agent->id,
            'status' => 'in_progress',
        ]);
        Activity::factory()->create([
            'project_id' => $this->project->id,
            'responsible_id' => $otherAgent->id,
            'status' => 'in_progress',
        ]);

        Sanctum::actingAs($agent, ['*']);

        $response = $this->getJson('/api/v1/field-agent/dashboard')->assertStatus(200);

        $activityIds = collect($response->json('data.my_activities'))->pluck('id');
        $this->assertEquals([$myActivity->id], $activityIds->all());
    }

    /**
     * pending_upload counts submissions with a null synced_at — a real
     * offline-queued item not yet uploaded. Regression guard for
     * FieldController::submitData() leaving synced_at null on every
     * submission (the only endpoint the app actually submits through),
     * which made this counter climb forever and never come back down.
     */
    public function test_field_agent_dashboard_pending_upload_reflects_actual_sync_state(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $form = FieldForm::create([
            'project_id' => $this->project->id,
            'name' => 'Fiche de visite',
            'schema_json' => json_encode(['fields' => []]),
        ]);

        // A genuinely un-synced, offline-queued submission.
        \App\Models\FieldSubmission::factory()->create([
            'form_id' => $form->id,
            'agent_id' => $agent->id,
            'synced_at' => null,
        ]);

        Sanctum::actingAs($agent, ['*']);
        $before = $this->getJson('/api/v1/field-agent/dashboard')->assertStatus(200)->json('data.sync_status.pending_upload');
        $this->assertSame(1, $before);

        // Submitting through the real endpoint must count as synced immediately.
        $this->postJson(
            "/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit",
            ['data_json' => json_encode(['note' => 'ok'])]
        )->assertStatus(201);

        $after = $this->getJson('/api/v1/field-agent/dashboard')->assertStatus(200)->json('data.sync_status.pending_upload');
        $this->assertSame(1, $after);
    }

    public function test_field_agent_cannot_access_accountant_dashboard(): void
    {
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($agent, ['*']);

        $this->getJson('/api/v1/accountant/dashboard')->assertStatus(403);
    }

    public function test_accountant_dashboard_shows_pending_expenses_and_budget(): void
    {
        $budget = BudgetLine::factory()->create(['project_id' => $this->project->id, 'allocated' => 1000, 'spent' => 200]);
        Expense::factory()->create(['budget_line_id' => $budget->id, 'amount' => 100, 'status' => 'pending']);

        $accountant = User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']);
        Sanctum::actingAs($accountant, ['*']);

        $this->getJson('/api/v1/accountant/dashboard')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.pending_expenses')
            ->assertJsonStructure(['data' => ['budget_overview', 'over_budget_projects', 'forecasts', 'recent_validations']]);
    }

    public function test_donor_dashboard_aggregates_and_hides_raw_data(): void
    {
        // 'partner' is the merged Bailleur/Partenaire role (was 'funder' + 'partner' —
        // see 2026_07_27_014516_merge_funder_role_into_partner.php).
        $form = FieldForm::factory()->create(['project_id' => $this->project->id]);
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'status' => 'completed']);
        $agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        FieldSubmission::factory()->create([
            'form_id' => $form->id,
            'agent_id' => $agent->id,
            'activity_id' => $activity->id,
            'gps_lat' => 6.13,
            'gps_lng' => 1.22,
        ]);

        Risk::factory()->create([
            'project_id' => $this->project->id,
            'title' => 'Risque confidentiel bailleur',
            'probability' => 5,
            'impact' => 5,
            'status' => 'identified',
        ]);

        $partner = User::factory()->create(['org_id' => $this->org->id, 'role' => 'partner']);
        // partner/bailleur is scoped to project(s) it funds — see donor() in DashboardController.
        $this->project->members()->syncWithoutDetaching([$partner->id]);
        Sanctum::actingAs($partner, ['*']);

        $response = $this->getJson('/api/v1/donor/dashboard')->assertStatus(200);

        $body = $response->getContent();
        $this->assertStringNotContainsString('gps_lat', $body);
        $this->assertStringNotContainsString('photos_json', $body);
        // Priority 4: only the aggregate risk count reaches partner, never the risk's own fields.
        $this->assertStringNotContainsString('Risque confidentiel bailleur', $body);
        $this->assertStringNotContainsString('mitigation', $body);

        $projectPayload = collect($response->json('data.projects'))->firstWhere('id', $this->project->id);
        $this->assertArrayHasKey('field_data_points_collected', $projectPayload);
        $this->assertArrayHasKey('narrative', $projectPayload);
        $this->assertArrayNotHasKey('spent', $projectPayload);
        $this->assertSame(1, $projectPayload['risks_summary']['active_risks_count']);
        $this->assertSame(1, $projectPayload['risks_summary']['critical_or_high_count']);
    }

    public function test_generic_dashboard_endpoint_dispatches_by_own_role(): void
    {
        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        Sanctum::actingAs($seManager, ['*']);

        $this->getJson('/api/v1/dashboard')
            ->assertStatus(200)
            ->assertJsonStructure(['data' => ['kpi_comparison', 'global_realisation_rate', 'geo_coverage', 'data_quality_alerts']]);
    }
}
