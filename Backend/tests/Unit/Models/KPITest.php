<?php

namespace Tests\Unit\Models;

use App\Models\KPI;
use App\Models\KPIMeasure;
use App\Models\Project;
use PHPUnit\Framework\TestCase;
use Tests\TestCase as BaseTestCase;

class KPITest extends BaseTestCase
{
    /**
     * Test KPI calculation of performance percentage
     */
    public function test_calculate_performance(): void
    {
        $kpi = KPI::factory()->create([
            'target_value' => 100,
            'current_value' => 75,
        ]);

        $performance = $kpi->calculatePerformance();
        
        $this->assertEquals(75, $performance);
        $this->assertTrue($kpi->isOnTrack());
    }

    /**
     * Test KPI on-track status (>= 70%)
     */
    public function test_is_on_track(): void
    {
        $kpiOnTrack = KPI::factory()->create([
            'target_value' => 100,
            'current_value' => 75,
        ]);
        
        $kpiNotOnTrack = KPI::factory()->create([
            'target_value' => 100,
            'current_value' => 60,
        ]);

        $this->assertTrue($kpiOnTrack->isOnTrack());
        $this->assertFalse($kpiNotOnTrack->isOnTrack());
    }

    /**
     * Priority 6: threshold = 70% - (risk_score / 10), clamped to [50%, 70%].
     * A project's risk_score of 0 (the default) keeps the original fixed
     * 70% bar — the two tests above rely on exactly that.
     */
    public function test_on_track_threshold_lowers_as_project_risk_score_increases(): void
    {
        $highRiskProject = Project::factory()->create(['risk_score' => 100]);
        // 65% performance: below the fixed 70% bar, but above the
        // risk-adjusted threshold of 70 - (100/10) = 60%.
        $kpi = KPI::factory()->create([
            'project_id' => $highRiskProject->id,
            'target_value' => 100,
            'current_value' => 65,
        ]);

        $this->assertTrue($kpi->isOnTrack());
    }

    public function test_on_track_threshold_never_drops_below_the_50_percent_floor(): void
    {
        // risk_score capped at 100 in practice, but the clamp is defensive:
        // 70 - (400/10) = 30, which must still floor at 50, not go negative.
        $project = Project::factory()->create(['risk_score' => 400]);
        $kpi = KPI::factory()->create([
            'project_id' => $project->id,
            'target_value' => 100,
            'current_value' => 55,
        ]);

        $this->assertTrue($kpi->isOnTrack());

        $kpiBelowFloor = KPI::factory()->create([
            'project_id' => $project->id,
            'target_value' => 100,
            'current_value' => 45,
        ]);

        $this->assertFalse($kpiBelowFloor->isOnTrack());
    }

    public function test_zero_risk_score_keeps_the_original_70_percent_bar(): void
    {
        $project = Project::factory()->create(['risk_score' => 0]);
        $kpi = KPI::factory()->create([
            'project_id' => $project->id,
            'target_value' => 100,
            'current_value' => 65,
        ]);

        $this->assertFalse($kpi->isOnTrack());
    }

    /**
     * Test KPI with zero target value
     */
    public function test_calculate_performance_zero_target(): void
    {
        $kpi = KPI::factory()->create([
            'target_value' => 0,
            'current_value' => 0,
        ]);

        $performance = $kpi->calculatePerformance();
        
        $this->assertEquals(0, $performance);
    }

    /**
     * Test KPI exceeds target
     */
    public function test_performance_exceeds_target(): void
    {
        $kpi = KPI::factory()->create([
            'target_value' => 100,
            'current_value' => 150,
        ]);

        $performance = $kpi->calculatePerformance();
        
        $this->assertEquals(150, $performance);
    }

    /**
     * Test KPI has many measures
     */
    public function test_kpi_has_many_measures(): void
    {
        $kpi = KPI::factory()->create();
        
        KPIMeasure::factory(5)->create([
            'kpi_id' => $kpi->id,
        ]);

        $this->assertCount(5, $kpi->measures);
    }

    /**
     * Test KPI belongs to project
     */
    public function test_kpi_belongs_to_project(): void
    {
        $project = Project::factory()->create();
        $kpi = KPI::factory()->create([
            'project_id' => $project->id,
        ]);

        $this->assertTrue($kpi->project->is($project));
    }
}
