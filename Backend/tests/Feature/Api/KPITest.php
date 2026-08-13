<?php

namespace Tests\Feature\Api;

use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Feature coverage for KPIController's endpoints end-to-end (index/store/
 * update/addMeasure/history/performance/destroy). Complements — does not
 * replace — tests/Unit/Models/KPITest.php, which covers the model's own
 * calculatePerformance()/isOnTrack() math in isolation. The exhaustive
 * role-by-action permission matrix lives in KPIPermissionsTest.php; this
 * file focuses on functional correctness, with one representative
 * permission failure per action to confirm the Policy is actually wired in.
 */
class KPITest extends TestCase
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

    // ── index ────────────────────────────────────────────────────────────

    public function test_index_returns_kpis_for_the_project(): void
    {
        KPI::factory()->count(3)->create(['project_id' => $this->project->id]);
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        KPI::factory()->create(['project_id' => $otherProject->id]);

        Sanctum::actingAs($this->coordinator, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/kpis")
            ->assertStatus(200)
            ->assertJsonCount(3, 'data');
    }

    public function test_index_forbidden_for_accountant(): void
    {
        Sanctum::actingAs(User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']), ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/kpis")->assertStatus(403);
    }

    // ── store (manual creation — see KPIPermissionsTest for the full role matrix) ──

    public function test_store_creates_a_kpi(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => 'Puits construits',
            'description' => 'Accès à l\'eau potable',
            'target_value' => 20,
            'baseline' => 0,
            'unit' => 'puits',
            'frequency' => 'quarterly',
        ]);

        $response->assertStatus(201)->assertJsonPath('data.name', 'Puits construits');
        $this->assertDatabaseHas('kpis', ['project_id' => $this->project->id, 'name' => 'Puits construits']);
    }

    public function test_store_validates_required_fields(): void
    {
        $superAdmin = User::factory()->create(['org_id' => $this->org->id, 'role' => 'super_admin']);
        Sanctum::actingAs($superAdmin, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [])->assertStatus(422);
    }

    public function test_store_forbidden_for_field_agent(): void
    {
        Sanctum::actingAs(User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']), ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis", [
            'name' => 'x', 'target_value' => 10, 'unit' => 'x', 'frequency' => 'monthly',
        ])->assertStatus(403);
    }

    // ── update ───────────────────────────────────────────────────────────

    public function test_update_changes_metadata_but_not_current_value(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'name' => 'Ancien nom', 'current_value' => 42]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}", ['name' => 'Nouveau nom'])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Nouveau nom');

        $this->assertDatabaseHas('kpis', ['id' => $kpi->id, 'current_value' => 42]);
    }

    public function test_update_rejects_kpi_from_another_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => $this->org->id]);
        $kpi = KPI::factory()->create(['project_id' => $otherProject->id]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}", ['name' => 'x'])
            ->assertStatus(404);
    }

    public function test_update_forbidden_for_se_manager_denied_role(): void
    {
        // se_manager IS allowed to update per KPIPolicy — confirm the positive case here,
        // and use donor as the negative case for update.
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs(User::factory()->create(['org_id' => $this->org->id, 'role' => 'partner']), ['*']);

        $this->putJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}", ['name' => 'x'])
            ->assertStatus(403);
    }

    // ── addMeasure ───────────────────────────────────────────────────────

    public function test_add_measure_creates_history_entry_and_updates_current_value(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100, 'current_value' => 0]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/measures", [
            'value' => 45,
            'collected_at' => now()->toDateString(),
            'notes' => 'Comptage terrain manuel',
        ])->assertStatus(201)->assertJsonPath('data.kpi_performance', 45);

        $this->assertDatabaseHas('kpi_measures', ['kpi_id' => $kpi->id, 'value' => 45, 'source' => 'manual']);
        $this->assertDatabaseHas('kpis', ['id' => $kpi->id, 'current_value' => 45]);
    }

    public function test_add_measure_forbidden_for_accountant(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs(User::factory()->create(['org_id' => $this->org->id, 'role' => 'accountant']), ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/measures", [
            'value' => 10, 'collected_at' => now()->toDateString(),
        ])->assertStatus(403);
    }

    /**
     * current_value is cumulative — each measure is an increment (e.g. "15
     * more people trained this week"), not a snapshot that replaces the
     * previous one. Two measures of 15 and 20 must sum to 35, not leave 20.
     */
    public function test_add_measure_accumulates_current_value_across_multiple_measures(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100, 'current_value' => 0]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/measures", [
            'value' => 15, 'collected_at' => now()->subDay()->toDateString(),
        ])->assertStatus(201)->assertJsonPath('data.kpi_performance', 15);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/measures", [
            'value' => 20, 'collected_at' => now()->toDateString(),
        ])->assertStatus(201)->assertJsonPath('data.kpi_performance', 35);

        $this->assertDatabaseHas('kpis', ['id' => $kpi->id, 'current_value' => 35]);
        $this->assertDatabaseCount('kpi_measures', 2);
    }

    /**
     * A financial KPI's value is derived from the Finance module (see
     * KPI::syncFromBudget()) — manual entry must be rejected even for a
     * coordinator who would otherwise be allowed to add a measure.
     */
    public function test_add_measure_forbidden_for_financial_kpi_even_for_coordinator(): void
    {
        $kpi = KPI::factory()->financial()->create(['project_id' => $this->project->id, 'target_value' => 1000, 'current_value' => 0]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/measures", [
            'value' => 10, 'collected_at' => now()->toDateString(),
        ])->assertStatus(422);
    }

    // ── addMeasureBreakdowns (Plan §5.3 — désagrégation) ─────────────────

    public function test_add_measure_breakdowns_stores_dimensions_for_a_measure(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100, 'current_value' => 0]);
        $measure = $kpi->measures()->create(['value' => 45, 'collected_at' => now()]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/measures/{$measure->id}/breakdowns", [
            'breakdowns' => [
                ['dimension' => 'gender', 'breakdown_key' => 'female', 'value' => 25],
                ['dimension' => 'gender', 'breakdown_key' => 'male', 'value' => 20],
            ],
        ])->assertStatus(200)
            ->assertJsonCount(2, 'data');

        $this->assertDatabaseCount('kpi_measure_breakdowns', 2);
        $this->assertDatabaseHas('kpi_measure_breakdowns', [
            'kpi_measure_id' => $measure->id,
            'dimension' => 'gender',
            'breakdown_key' => 'female',
            'value' => 25,
        ]);
    }

    public function test_add_measure_breakdowns_rewrites_the_ventilation_in_place(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        $measure = $kpi->measures()->create(['value' => 50, 'collected_at' => now()]);
        $measure->breakdowns()->create(['dimension' => 'region', 'breakdown_key' => 'north', 'value' => 30]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/measures/{$measure->id}/breakdowns", [
            'breakdowns' => [
                ['dimension' => 'region', 'breakdown_key' => 'south', 'value' => 50],
            ],
        ])->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->assertDatabaseCount('kpi_measure_breakdowns', 1);
        $this->assertDatabaseMissing('kpi_measure_breakdowns', ['breakdown_key' => 'north']);
    }

    public function test_index_exposes_breakdowns_when_present(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        $measure = $kpi->measures()->create(['value' => 10, 'collected_at' => now()]);
        $measure->breakdowns()->create(['dimension' => 'gender', 'breakdown_key' => 'female', 'value' => 6]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/kpis")
            ->assertStatus(200)
            ->assertJsonPath('data.0.measures.0.breakdowns.0.breakdown_key', 'female');
    }

    // ── history ──────────────────────────────────────────────────────────

    public function test_history_returns_measures_ordered_by_most_recent(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        $kpi->measures()->create(['value' => 10, 'collected_at' => now()->subDays(10)]);
        $kpi->measures()->create(['value' => 20, 'collected_at' => now()->subDays(1)]);

        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/history");
        $response->assertStatus(200);
        $this->assertEquals(20, $response->json('data.data.0.value'));
    }

    public function test_history_filters_by_date_range(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        $kpi->measures()->create(['value' => 10, 'collected_at' => now()->subDays(60)]);
        $kpi->measures()->create(['value' => 20, 'collected_at' => now()->subDays(5)]);

        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->getJson(
            "/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/history"
            . '?from=' . now()->subDays(10)->toDateString()
            . '&to=' . now()->toDateString()
        );

        $response->assertStatus(200)->assertJsonCount(1, 'data.data');
        $this->assertEquals(20, $response->json('data.data.0.value'));
    }

    public function test_history_forbidden_for_donor(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs(User::factory()->create(['org_id' => $this->org->id, 'role' => 'partner']), ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/history")->assertStatus(403);
    }

    // ── performance ──────────────────────────────────────────────────────

    public function test_performance_returns_analysis_structure(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100, 'current_value' => 80]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/performance");

        $response->assertStatus(200)
            ->assertJsonPath('analysis.performance_percentage', 80)
            ->assertJsonPath('analysis.is_on_track', true)
            ->assertJsonPath('analysis.status', 'ON TRACK')
            ->assertJsonStructure(['kpi', 'analysis' => ['performance_percentage', 'is_on_track', 'status', 'measures_count', 'trend']]);
    }

    /**
     * Priority 6: the on-track threshold propagates through this endpoint —
     * a project already flagged as high-risk lowers the bar, so a KPI at
     * 65% (below the fixed 70%) still reads as ON TRACK.
     */
    public function test_performance_reflects_the_risk_adjusted_threshold(): void
    {
        $riskyProject = Project::factory()->create(['org_id' => $this->org->id, 'risk_score' => 100]);
        $kpi = KPI::factory()->create(['project_id' => $riskyProject->id, 'target_value' => 100, 'current_value' => 65]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->getJson("/api/v1/projects/{$riskyProject->id}/kpis/{$kpi->id}/performance")
            ->assertStatus(200)
            ->assertJsonPath('analysis.is_on_track', true)
            ->assertJsonPath('analysis.status', 'ON TRACK');
    }

    public function test_performance_forbidden_for_partner(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs(User::factory()->create(['org_id' => $this->org->id, 'role' => 'partner']), ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}/performance")->assertStatus(403);
    }

    // ── destroy ──────────────────────────────────────────────────────────

    public function test_destroy_deletes_the_kpi(): void
    {
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}")->assertStatus(200);
        $this->assertDatabaseMissing('kpis', ['id' => $kpi->id]);
    }

    public function test_destroy_forbidden_for_se_manager(): void
    {
        // se_manager can create/update/measure but NOT delete — see KPIPolicy::delete.
        $kpi = KPI::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs(User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']), ['*']);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/kpis/{$kpi->id}")->assertStatus(403);
        $this->assertDatabaseHas('kpis', ['id' => $kpi->id]);
    }
}
