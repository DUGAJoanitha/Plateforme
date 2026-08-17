<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\AIRecommendation;
use App\Models\BudgetLine;
use App\Models\KPI;
use App\Models\Notification;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "5.6 IA de prédiction et d'analyse" (cahier des charges) — locks in
 * App\Console\Commands\ScanProjectPredictions: automatic project scoring,
 * genuinely forward-looking delay forecasting (not just "already late"),
 * quantified budget-reduction recommendations, and off-track KPI flags —
 * all persisted as real AIRecommendation rows, idempotently.
 */
class ScanProjectPredictionsTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
    }

    private function recommendation(int $projectId, string $sourceType, ?int $sourceId = null)
    {
        return AIRecommendation::where('project_id', $projectId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereNull('read_at')
            ->first();
    }

    public function test_recalculates_and_persists_the_projects_risk_score(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active', 'risk_score' => 0]);
        Activity::factory()->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(5)]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 100, 'spent' => 95]);

        $this->artisan('predictions:scan')->assertSuccessful();

        $this->assertGreaterThan(0, $project->fresh()->risk_score);
    }

    public function test_creates_a_failure_risk_recommendation_when_the_score_is_high(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        Activity::factory()->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(5)]);
        Activity::factory()->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(3)]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 100, 'spent' => 95]);

        $this->artisan('predictions:scan');

        $rec = $this->recommendation($project->id, 'failure_risk');
        $this->assertNotNull($rec);
        $content = json_decode($rec->content, true);
        $this->assertMatchesRegularExpression('/Risque (élevé|critique) d\'échec du projet : \d+%/', $content['description']);
    }

    public function test_does_not_duplicate_the_failure_risk_recommendation_across_runs(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        Activity::factory()->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(10)]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 100, 'spent' => 95]);

        $this->artisan('predictions:scan');
        $this->artisan('predictions:scan');

        $this->assertSame(1, AIRecommendation::where('project_id', $project->id)->where('source_type', 'failure_risk')->count());
    }

    // ── A9 — flux d'alertes Smart : notification poussée sur une nouvelle recommandation sévère ──

    public function test_a_new_high_severity_recommendation_pushes_a_notification(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        Activity::factory()->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(10)]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 100, 'spent' => 95]);

        $this->artisan('predictions:scan');

        $this->assertDatabaseHas('notifications', [
            'user_id' => $coordinator->id,
            'type' => 'ai_suggestion',
        ]);
    }

    public function test_a_still_unresolved_recommendation_does_not_renotify_on_the_next_run(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        Activity::factory()->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(10)]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 100, 'spent' => 95]);

        $this->artisan('predictions:scan');
        $afterFirstRun = Notification::where('user_id', $coordinator->id)->where('type', 'ai_suggestion')->count();
        $this->assertGreaterThan(0, $afterFirstRun);

        $this->artisan('predictions:scan');

        // Still-unresolved recommendations (failure_risk and/or budget_reduction
        // both plausibly fire from this fixture) must not renotify — the count
        // must hold steady across a second run, not double.
        $this->assertSame(
            $afterFirstRun,
            Notification::where('user_id', $coordinator->id)->where('type', 'ai_suggestion')->count()
        );
    }

    public function test_a_medium_severity_recommendation_does_not_push_a_notification(): void
    {
        $seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        KPI::factory()->create([
            'project_id' => $project->id,
            'type' => 'project',
            'target_value' => 100,
            'current_value' => 10,
        ]);

        $this->artisan('predictions:scan');

        // The KPI-off-track recommendation is always MEDIUM priority — never
        // notification-worthy on its own (see ScanProjectPredictions::flagOffTrackKpis()).
        $this->assertDatabaseMissing('notifications', [
            'user_id' => $seManager->id,
            'type' => 'ai_suggestion',
        ]);
    }

    public function test_resolves_the_failure_risk_recommendation_once_the_score_drops(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        $activity = Activity::factory()->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(10)]);
        $budgetLine = BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 100, 'spent' => 95]);

        $this->artisan('predictions:scan');
        $rec = $this->recommendation($project->id, 'failure_risk');
        $this->assertNotNull($rec);

        // Both contributing factors resolved — score must drop back below
        // even the MEDIUM ("modéré") floor, not just off CRITICAL/HIGH.
        $activity->update(['status' => 'completed']);
        $budgetLine->update(['spent' => 10]);
        $this->artisan('predictions:scan');

        $this->assertNotNull($rec->fresh()->read_at);
    }

    public function test_forecasts_a_not_yet_overdue_activity_falling_behind_pace(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        $activity = Activity::factory()->create([
            'project_id' => $project->id,
            'name' => 'Formation des agents',
            'status' => 'in_progress',
            'start_date' => now()->subDays(20),
            'end_date' => now()->addDays(5), // 25-day span, 80% elapsed
            'progress' => 10, // far behind the 80% elapsed
        ]);

        $this->artisan('predictions:scan');

        $rec = $this->recommendation($project->id, 'forecasted_delay', $activity->id);
        $this->assertNotNull($rec);
        $content = json_decode($rec->content, true);
        $this->assertStringContainsString('Formation des agents', $content['description']);
    }

    public function test_does_not_forecast_delay_for_an_activity_on_pace(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        Activity::factory()->create([
            'project_id' => $project->id,
            'status' => 'in_progress',
            'start_date' => now()->subDays(10),
            'end_date' => now()->addDays(10), // 50% elapsed
            'progress' => 55, // ahead of pace
        ]);

        $this->artisan('predictions:scan');

        $this->assertSame(0, AIRecommendation::where('project_id', $project->id)->where('source_type', 'forecasted_delay')->count());
    }

    public function test_resolves_the_forecast_once_the_activity_catches_up(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        $activity = Activity::factory()->create([
            'project_id' => $project->id,
            'status' => 'in_progress',
            'start_date' => now()->subDays(20),
            'end_date' => now()->addDays(5),
            'progress' => 10,
        ]);
        $this->artisan('predictions:scan');
        $rec = $this->recommendation($project->id, 'forecasted_delay', $activity->id);
        $this->assertNotNull($rec);

        $activity->update(['progress' => 90]);
        $this->artisan('predictions:scan');

        $this->assertNotNull($rec->fresh()->read_at);
    }

    public function test_suggests_a_quantified_budget_reduction(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->org->id,
            'status' => 'active',
            'start_date' => now()->subMonths(2),
            'end_date' => now()->addMonth(),
        ]);
        $budgetLine = BudgetLine::factory()->create([
            'project_id' => $project->id,
            'category' => 'Logistique',
            'allocated' => 1_000_000,
            'spent' => 800_000, // burn rate projects to overshoot by project end
        ]);

        $this->artisan('predictions:scan');

        $rec = $this->recommendation($project->id, 'budget_reduction', $budgetLine->id);
        $this->assertNotNull($rec);
        $content = json_decode($rec->content, true);
        $this->assertStringContainsString('Logistique', $content['description']);
        $this->assertMatchesRegularExpression('/de \d+%/', $content['description']);
    }

    public function test_resolves_the_budget_reduction_once_back_on_track(): void
    {
        $project = Project::factory()->create([
            'org_id' => $this->org->id,
            'status' => 'active',
            'start_date' => now()->subMonths(2),
            'end_date' => now()->addMonth(),
        ]);
        $budgetLine = BudgetLine::factory()->create([
            'project_id' => $project->id,
            'allocated' => 1_000_000,
            'spent' => 800_000,
        ]);
        $this->artisan('predictions:scan');
        $rec = $this->recommendation($project->id, 'budget_reduction', $budgetLine->id);
        $this->assertNotNull($rec);

        // Allocation revised well upward — no longer trending toward overshoot.
        $budgetLine->update(['allocated' => 10_000_000]);
        $this->artisan('predictions:scan');

        $this->assertNotNull($rec->fresh()->read_at);
    }

    public function test_flags_an_off_track_kpi_as_a_recommendation(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        $kpi = KPI::factory()->create([
            'project_id' => $project->id,
            'name' => 'Bénéficiaires formés',
            'target_value' => 100,
            'current_value' => 10,
        ]);

        $this->artisan('predictions:scan');

        $rec = $this->recommendation($project->id, 'kpi_off_track', $kpi->id);
        $this->assertNotNull($rec);
        $content = json_decode($rec->content, true);
        $this->assertStringContainsString('Bénéficiaires formés', $content['description']);
    }

    public function test_resolves_the_kpi_recommendation_once_back_on_track(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'active']);
        $kpi = KPI::factory()->create(['project_id' => $project->id, 'target_value' => 100, 'current_value' => 10]);
        $this->artisan('predictions:scan');
        $rec = $this->recommendation($project->id, 'kpi_off_track', $kpi->id);
        $this->assertNotNull($rec);

        $kpi->update(['current_value' => 90]);
        $this->artisan('predictions:scan');

        $this->assertNotNull($rec->fresh()->read_at);
    }

    public function test_projects_that_are_not_active_or_on_hold_are_not_scanned(): void
    {
        $project = Project::factory()->create(['org_id' => $this->org->id, 'status' => 'completed', 'risk_score' => 0]);
        Activity::factory()->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(30)]);

        $this->artisan('predictions:scan');

        $this->assertSame(0.0, (float) $project->fresh()->risk_score);
    }
}
