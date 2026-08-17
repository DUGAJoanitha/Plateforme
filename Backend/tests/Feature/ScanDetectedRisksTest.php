<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\BudgetLine;
use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Risk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Identification des risques" is meant to be the app's job, not a manual
 * form — this locks in App\Console\Commands\ScanDetectedRisks: four
 * project-level signals (dépassement budgétaire, retard global, risque
 * d'échec projet, faible suivi terrain — cahier des charges 5.11) become real
 * Risk records automatically, idempotently, and self-resolve once the
 * underlying condition clears. Complements RiskTest.php (manual creation,
 * untouched by this) and RiskSuggestionTest.php (the older, generic
 * project-type-based suggestion flow, also untouched).
 */
class ScanDetectedRisksTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $coordinator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
    }

    /**
     * 60-day project, 30 days elapsed (50% of time) unless overridden —
     * a neutral timeline most rules below adjust from.
     */
    private function makeProject(array $overrides = []): Project
    {
        return Project::factory()->create(array_merge([
            'org_id' => $this->org->id,
            'status' => 'active',
            'start_date' => now()->subDays(30),
            'end_date' => now()->addDays(30),
        ], $overrides));
    }

    /**
     * created_at isn't in FieldSubmission::$fillable, so the factory's
     * create() would silently drop it — forceFill() bypasses mass-assignment
     * protection for this one backdated timestamp.
     */
    private function submissionAt(FieldForm $form, $createdAt): FieldSubmission
    {
        $submission = FieldSubmission::factory()->create(['form_id' => $form->id]);
        $submission->forceFill(['created_at' => $createdAt])->save();

        return $submission;
    }

    /** Same idea as submissionAt(), but backdates updated_at with status='validated' — B3's proxy for "date de validation". */
    private function validatedSubmissionAt(FieldForm $form, $updatedAt): FieldSubmission
    {
        $submission = FieldSubmission::factory()->create(['form_id' => $form->id, 'status' => 'validated']);
        $submission->forceFill(['updated_at' => $updatedAt])->save();

        return $submission;
    }

    // ── Règle 1 : dépassement budgétaire (consommation > 90% ET rythme physique < 80% du rythme temporel) ──

    public function test_detects_budget_overrun_when_spend_outpaces_physical_progress(): void
    {
        $project = $this->makeProject(); // 50% du temps écoulé
        Activity::factory()->create(['project_id' => $project->id, 'progress' => 10, 'end_date' => now()->addDays(10)]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 1_000_000, 'spent' => 950_000]);

        $this->artisan('risks:scan-detected')->assertSuccessful();

        $risk = Risk::where('project_id', $project->id)->where('source_type', 'budget_overrun')->first();
        $this->assertNotNull($risk);
        $this->assertSame('Financier', $risk->category);
        $this->assertSame(5, $risk->probability);
        $this->assertSame(5, $risk->impact);
        $this->assertNull($risk->identified_by);
        $this->assertNotNull($risk->mitigation);
        $this->assertSame('identified', $risk->status);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $this->coordinator->id,
            'type' => 'risk_alert',
        ]);
    }

    public function test_no_budget_overrun_risk_when_physical_progress_keeps_pace(): void
    {
        $project = $this->makeProject(); // 50% du temps écoulé
        Activity::factory()->create(['project_id' => $project->id, 'progress' => 60, 'end_date' => now()->addDays(10)]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 1_000_000, 'spent' => 950_000]);

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'budget_overrun')->count());
    }

    public function test_does_not_duplicate_budget_overrun_risk_on_a_second_run(): void
    {
        $project = $this->makeProject();
        Activity::factory()->create(['project_id' => $project->id, 'progress' => 0, 'end_date' => now()->addDays(10)]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 1_000_000, 'spent' => 950_000]);

        $this->artisan('risks:scan-detected');
        $this->artisan('risks:scan-detected');

        $this->assertSame(1, Risk::where('source_type', 'budget_overrun')->count());
    }

    public function test_auto_closes_budget_overrun_risk_once_consumption_drops(): void
    {
        $project = $this->makeProject();
        Activity::factory()->create(['project_id' => $project->id, 'progress' => 0, 'end_date' => now()->addDays(10)]);
        $budgetLine = BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 1_000_000, 'spent' => 950_000]);
        $this->artisan('risks:scan-detected');
        $risk = Risk::where('source_type', 'budget_overrun')->firstOrFail();

        $budgetLine->update(['allocated' => 5_000_000]); // consumption falls to 19%
        $this->artisan('risks:scan-detected');

        $this->assertSame('closed', $risk->fresh()->status);
        $this->assertNotNull($risk->fresh()->closed_at);
    }

    // ── Règle 2 : retard global (3+ activités en retard de plus de 7 jours) ──

    public function test_detects_global_delay_when_three_or_more_activities_are_overdue(): void
    {
        $project = $this->makeProject();
        Activity::factory()->count(3)->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(10)]);

        $this->artisan('risks:scan-detected');

        $risk = Risk::where('project_id', $project->id)->where('source_type', 'activity_delay')->first();
        $this->assertNotNull($risk);
        $this->assertSame('Logistique', $risk->category);
        $this->assertSame(5, $risk->probability);
        $this->assertSame(4, $risk->impact);
        $this->assertNotNull($risk->mitigation);
    }

    public function test_no_global_delay_risk_with_fewer_than_three_overdue_activities(): void
    {
        $project = $this->makeProject();
        Activity::factory()->count(2)->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(10)]);

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'activity_delay')->count());
    }

    public function test_no_global_delay_risk_when_overdue_by_seven_days_or_less(): void
    {
        $project = $this->makeProject();
        Activity::factory()->count(3)->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(3)]);

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'activity_delay')->count());
    }

    public function test_completed_and_cancelled_activities_are_never_counted_as_overdue(): void
    {
        $project = $this->makeProject();
        Activity::factory()->create(['project_id' => $project->id, 'status' => 'completed', 'end_date' => now()->subDays(10)]);
        Activity::factory()->create(['project_id' => $project->id, 'status' => 'cancelled', 'end_date' => now()->subDays(10)]);
        Activity::factory()->count(2)->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(10)]);

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'activity_delay')->count());
    }

    public function test_auto_closes_global_delay_risk_once_activities_catch_up(): void
    {
        $project = $this->makeProject();
        $activities = Activity::factory()->count(3)->create(['project_id' => $project->id, 'status' => 'in_progress', 'end_date' => now()->subDays(10)]);
        $this->artisan('risks:scan-detected');
        $risk = Risk::where('source_type', 'activity_delay')->firstOrFail();

        foreach ($activities as $activity) {
            $activity->update(['status' => 'completed']);
        }
        $this->artisan('risks:scan-detected');

        $this->assertSame('closed', $risk->fresh()->status);
    }

    // ── Règle 3 : risque d'échec projet (exécution < 50% après 50% du temps écoulé) ──

    public function test_detects_project_failure_risk_past_the_halfway_mark(): void
    {
        // 60 jours au total, 40 écoulés = 66.7% du temps.
        $project = $this->makeProject(['start_date' => now()->subDays(40), 'end_date' => now()->addDays(20), 'risk_score' => 82.0]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 1_000_000, 'spent' => 300_000]); // 30% < 50%

        $this->artisan('risks:scan-detected');

        $risk = Risk::where('project_id', $project->id)->where('source_type', 'project_failure')->first();
        $this->assertNotNull($risk);
        $this->assertSame('Financier', $risk->category);
        $this->assertSame(5, $risk->probability);
        $this->assertSame(5, $risk->impact);
        $this->assertStringContainsString('82', $risk->description);
    }

    public function test_no_project_failure_risk_before_the_halfway_mark(): void
    {
        // 60 jours au total, 10 écoulés = 16.7% du temps.
        $project = $this->makeProject(['start_date' => now()->subDays(10), 'end_date' => now()->addDays(50)]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 1_000_000, 'spent' => 300_000]);

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'project_failure')->count());
    }

    public function test_no_project_failure_risk_when_execution_keeps_pace(): void
    {
        $project = $this->makeProject(['start_date' => now()->subDays(40), 'end_date' => now()->addDays(20)]);
        BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 1_000_000, 'spent' => 700_000]); // 70% >= 50%

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'project_failure')->count());
    }

    public function test_auto_closes_project_failure_risk_once_execution_catches_up(): void
    {
        $project = $this->makeProject(['start_date' => now()->subDays(40), 'end_date' => now()->addDays(20)]);
        $budgetLine = BudgetLine::factory()->create(['project_id' => $project->id, 'allocated' => 1_000_000, 'spent' => 300_000]);
        $this->artisan('risks:scan-detected');
        $risk = Risk::where('source_type', 'project_failure')->firstOrFail();

        $budgetLine->update(['spent' => 600_000]); // 60% >= 50%
        $this->artisan('risks:scan-detected');

        $this->assertSame('closed', $risk->fresh()->status);
    }

    // ── Règle 4 : faible suivi terrain (aucune soumission depuis 30 jours) ──

    public function test_detects_low_field_activity_when_no_recent_submission(): void
    {
        $project = $this->makeProject(['start_date' => now()->subDays(45)]);
        $form = FieldForm::factory()->create(['project_id' => $project->id]);
        $this->submissionAt($form, now()->subDays(45));

        $this->artisan('risks:scan-detected');

        $risk = Risk::where('project_id', $project->id)->where('source_type', 'low_field_activity')->first();
        $this->assertNotNull($risk);
        $this->assertSame('Technique', $risk->category);
        $this->assertSame(3, $risk->probability);
        $this->assertSame(4, $risk->impact);
    }

    public function test_no_low_field_activity_risk_with_a_recent_submission(): void
    {
        $project = $this->makeProject(['start_date' => now()->subDays(45)]);
        $form = FieldForm::factory()->create(['project_id' => $project->id]);
        $this->submissionAt($form, now()->subDays(5));

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'low_field_activity')->count());
    }

    public function test_no_low_field_activity_risk_for_a_project_started_recently(): void
    {
        $project = $this->makeProject(['start_date' => now()->subDays(10)]);

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'low_field_activity')->count());
    }

    public function test_auto_closes_low_field_activity_risk_once_a_submission_comes_in(): void
    {
        $project = $this->makeProject(['start_date' => now()->subDays(45)]);
        $form = FieldForm::factory()->create(['project_id' => $project->id]);
        $this->submissionAt($form, now()->subDays(45));
        $this->artisan('risks:scan-detected');
        $risk = Risk::where('source_type', 'low_field_activity')->firstOrFail();

        $this->submissionAt($form, now());
        $this->artisan('risks:scan-detected');

        $this->assertSame('closed', $risk->fresh()->status);
    }

    // ── Règle 5 (B3, KRI) : blocage de la validation S&E (aucune validation depuis 45 jours) ──

    public function test_detects_se_validation_stale_when_submissions_exist_but_none_validated_recently(): void
    {
        $project = $this->makeProject();
        $form = FieldForm::factory()->create(['project_id' => $project->id]);
        // A submission exists (keeps rule 4 from also firing) but its last
        // validation is old.
        $this->submissionAt($form, now()->subDays(2));
        $this->validatedSubmissionAt($form, now()->subDays(50));

        $this->artisan('risks:scan-detected');

        $risk = Risk::where('project_id', $project->id)->where('source_type', 'se_validation_stale')->first();
        $this->assertNotNull($risk);
        $this->assertSame('Technique', $risk->category);
        $this->assertNull($risk->identified_by);
    }

    public function test_no_se_validation_stale_risk_with_a_recent_validation(): void
    {
        $project = $this->makeProject();
        $form = FieldForm::factory()->create(['project_id' => $project->id]);
        $this->validatedSubmissionAt($form, now()->subDays(5));

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'se_validation_stale')->count());
    }

    public function test_no_se_validation_stale_risk_when_there_are_no_submissions_at_all(): void
    {
        $project = $this->makeProject();
        FieldForm::factory()->create(['project_id' => $project->id]);

        $this->artisan('risks:scan-detected');

        // Nothing to validate yet isn't the same failure mode as "validation
        // stopped" — rule 4 (low_field_activity) already covers the
        // no-submissions-at-all case, this rule shouldn't double up on it.
        $this->assertSame(0, Risk::where('source_type', 'se_validation_stale')->count());
    }

    public function test_auto_closes_se_validation_stale_risk_once_a_validation_comes_in(): void
    {
        $project = $this->makeProject();
        $form = FieldForm::factory()->create(['project_id' => $project->id]);
        $this->submissionAt($form, now()->subDays(2));
        $this->validatedSubmissionAt($form, now()->subDays(50));
        $this->artisan('risks:scan-detected');
        $risk = Risk::where('source_type', 'se_validation_stale')->firstOrFail();

        $this->validatedSubmissionAt($form, now());
        $this->artisan('risks:scan-detected');

        $this->assertSame('closed', $risk->fresh()->status);
    }

    // ── Règle 6 (A3) : détecteur d'incohérence finance <-> terrain ──

    public function test_detects_finance_operational_gap_when_cost_per_unit_exceeds_the_expected_range(): void
    {
        $project = $this->makeProject();
        $kpi = KPI::factory()->create(['project_id' => $project->id, 'type' => 'project', 'current_value' => 50]);
        $budgetLine = BudgetLine::factory()->create([
            'project_id' => $project->id,
            'category' => 'Vaccins',
            'allocated' => 1_000_000,
            'spent' => 500_000, // 500 000 / 50 = 10 000 par unité
            'expected_unit_cost_min' => 1000,
            'expected_unit_cost_max' => 3000,
            'unit_kpi_id' => $kpi->id,
        ]);

        $this->artisan('risks:scan-detected');

        $risk = Risk::where('project_id', $project->id)
            ->where('source_type', 'finance_operational_gap')
            ->where('source_id', $budgetLine->id)
            ->first();
        $this->assertNotNull($risk);
        $this->assertSame('Financier', $risk->category);
        $this->assertStringContainsString('Écart anormal', $risk->description);
        $this->assertNotNull($risk->mitigation);
    }

    public function test_no_finance_operational_gap_risk_when_cost_per_unit_is_within_range(): void
    {
        $project = $this->makeProject();
        $kpi = KPI::factory()->create(['project_id' => $project->id, 'type' => 'project', 'current_value' => 250]);
        BudgetLine::factory()->create([
            'project_id' => $project->id,
            'allocated' => 1_000_000,
            'spent' => 500_000, // 500 000 / 250 = 2 000 par unité — dans la fourchette
            'expected_unit_cost_min' => 1000,
            'expected_unit_cost_max' => 3000,
            'unit_kpi_id' => $kpi->id,
        ]);

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'finance_operational_gap')->count());
    }

    public function test_no_finance_operational_gap_risk_without_a_configured_unit_cost_range(): void
    {
        $project = $this->makeProject();
        $kpi = KPI::factory()->create(['project_id' => $project->id, 'type' => 'project', 'current_value' => 50]);
        BudgetLine::factory()->create([
            'project_id' => $project->id,
            'allocated' => 1_000_000,
            'spent' => 500_000,
            'expected_unit_cost_min' => null,
            'expected_unit_cost_max' => null,
            'unit_kpi_id' => $kpi->id,
        ]);

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'finance_operational_gap')->count());
    }

    public function test_no_finance_operational_gap_risk_when_nothing_delivered_yet(): void
    {
        $project = $this->makeProject();
        $kpi = KPI::factory()->create(['project_id' => $project->id, 'type' => 'project', 'current_value' => 0]);
        BudgetLine::factory()->create([
            'project_id' => $project->id,
            'allocated' => 1_000_000,
            'spent' => 500_000,
            'expected_unit_cost_min' => 1000,
            'expected_unit_cost_max' => 3000,
            'unit_kpi_id' => $kpi->id,
        ]);

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('source_type', 'finance_operational_gap')->count());
    }

    public function test_auto_closes_finance_operational_gap_risk_once_back_in_range(): void
    {
        $project = $this->makeProject();
        $kpi = KPI::factory()->create(['project_id' => $project->id, 'type' => 'project', 'current_value' => 50]);
        $budgetLine = BudgetLine::factory()->create([
            'project_id' => $project->id,
            'allocated' => 1_000_000,
            'spent' => 500_000,
            'expected_unit_cost_min' => 1000,
            'expected_unit_cost_max' => 3000,
            'unit_kpi_id' => $kpi->id,
        ]);
        $this->artisan('risks:scan-detected');
        $risk = Risk::where('source_type', 'finance_operational_gap')->where('source_id', $budgetLine->id)->firstOrFail();

        // More units delivered brings the cost/unit back within range.
        $kpi->update(['current_value' => 250]);
        $this->artisan('risks:scan-detected');

        $this->assertSame('closed', $risk->fresh()->status);
    }

    // ── Général ──

    /**
     * A manually-declared risk (source_type null, via RiskController::store())
     * is never touched by the auto-close pass — only app-detected ones are.
     */
    public function test_a_manually_declared_risk_is_never_auto_closed(): void
    {
        $project = $this->makeProject();
        $risk = Risk::factory()->create([
            'project_id' => $project->id,
            'source_type' => null,
            'status' => 'identified',
        ]);

        $this->artisan('risks:scan-detected');

        $this->assertSame('identified', $risk->fresh()->status);
    }

    public function test_projects_that_are_not_active_or_on_hold_are_not_scanned(): void
    {
        $completedProject = $this->makeProject(['status' => 'completed', 'start_date' => now()->subDays(40), 'end_date' => now()->addDays(20)]);
        BudgetLine::factory()->create(['project_id' => $completedProject->id, 'allocated' => 1_000_000, 'spent' => 950_000]);
        Activity::factory()->create(['project_id' => $completedProject->id, 'progress' => 0, 'end_date' => now()->addDays(10)]);

        $this->artisan('risks:scan-detected');

        $this->assertSame(0, Risk::where('project_id', $completedProject->id)->count());
    }
}
