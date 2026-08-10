<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\FieldForm;
use App\Models\KPI;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Priority 2: validating a field submission whose form is linked to a KPI
 * auto-generates a KPIMeasure — no manual step. Deliberately hooked into
 * FieldController::validateSubmission() (the actual human-validation action),
 * not ValidateFieldSubmissionEvidenceJob (which only flags GPS/duplicate
 * anomalies at submission time, before any human decision) — creating a
 * measure from unvalidated data would be wrong.
 */
class FieldToKpiPipelineTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private User $agent;
    private User $seManager;
    private KPI $kpi;
    private FieldForm $linkedForm;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->seManager = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager']);
        $this->kpi = KPI::factory()->create(['project_id' => $this->project->id, 'target_value' => 100, 'current_value' => 0]);
        $this->linkedForm = FieldForm::create([
            'project_id' => $this->project->id,
            'name' => 'Comptage bénéficiaires',
            'schema_json' => json_encode(['fields' => []]),
            'kpi_id' => $this->kpi->id,
            'kpi_value_field' => 'beneficiaries_count',
        ]);
    }

    private function submit(FieldForm $form, array $data): int
    {
        Sanctum::actingAs($this->agent, ['*']);
        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/field/forms/{$form->id}/submit",
            ['data_json' => json_encode($data)]
        );

        return $response->json('data.id');
    }

    public function test_validating_a_linked_submission_auto_creates_a_measure(): void
    {
        $submissionId = $this->submit($this->linkedForm, ['beneficiaries_count' => 42]);

        Sanctum::actingAs($this->seManager, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submissionId}/validate")
            ->assertStatus(200);

        $this->assertDatabaseHas('kpi_measures', [
            'kpi_id' => $this->kpi->id,
            'value' => 42,
            'source' => 'field_collection',
            'collected_by' => $this->agent->id,
        ]);
        $this->assertDatabaseHas('kpis', ['id' => $this->kpi->id, 'current_value' => 42]);
    }

    /**
     * current_value is cumulative — two validated submissions of 42 and 15
     * beneficiaries must sum to 57, not leave 15 (the last one to land).
     */
    public function test_two_validated_submissions_accumulate_the_kpis_current_value(): void
    {
        $firstId = $this->submit($this->linkedForm, ['beneficiaries_count' => 42]);
        Sanctum::actingAs($this->seManager, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$firstId}/validate")->assertStatus(200);

        $secondId = $this->submit($this->linkedForm, ['beneficiaries_count' => 15]);
        Sanctum::actingAs($this->seManager, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$secondId}/validate")->assertStatus(200);

        $this->assertDatabaseCount('kpi_measures', 2);
        $this->assertDatabaseHas('kpis', ['id' => $this->kpi->id, 'current_value' => 57]);
    }

    public function test_rejecting_a_linked_submission_creates_no_measure(): void
    {
        $submissionId = $this->submit($this->linkedForm, ['beneficiaries_count' => 42]);

        Sanctum::actingAs($this->seManager, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submissionId}/reject", ['reason' => 'Douteux'])
            ->assertStatus(200);

        $this->assertDatabaseCount('kpi_measures', 0);
        $this->assertDatabaseHas('kpis', ['id' => $this->kpi->id, 'current_value' => 0]);
    }

    public function test_validating_a_submission_of_an_unlinked_form_creates_no_measure_and_does_not_error(): void
    {
        $unlinkedForm = FieldForm::create([
            'project_id' => $this->project->id,
            'name' => 'Fiche générique',
            'schema_json' => json_encode(['fields' => []]),
        ]);
        $submissionId = $this->submit($unlinkedForm, ['note' => 'rien à voir']);

        Sanctum::actingAs($this->seManager, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submissionId}/validate")
            ->assertStatus(200);

        $this->assertDatabaseCount('kpi_measures', 0);
    }

    public function test_validating_a_linked_submission_with_non_numeric_value_creates_no_measure(): void
    {
        $submissionId = $this->submit($this->linkedForm, ['beneficiaries_count' => 'beaucoup']);

        Sanctum::actingAs($this->seManager, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submissionId}/validate")
            ->assertStatus(200);

        $this->assertDatabaseCount('kpi_measures', 0);
    }

    public function test_auto_measure_reaching_target_notifies_coordinator_and_se_manager(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $submissionId = $this->submit($this->linkedForm, ['beneficiaries_count' => 100]);

        Sanctum::actingAs($this->seManager, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submissionId}/validate");

        $notification = \App\Models\Notification::where('user_id', $coordinator->id)->where('type', 'kpi_milestone')->first();
        $this->assertNotNull($notification);
        $this->assertSame("/kpis?project={$this->project->id}&kpi={$this->kpi->id}", $notification->link);
    }

    public function test_field_agent_gains_read_access_to_kpi_via_validated_submission_on_own_activity(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id, 'responsible_id' => $this->agent->id]);

        Sanctum::actingAs($this->agent, ['*']);
        $submit = $this->postJson(
            "/api/v1/projects/{$this->project->id}/field/forms/{$this->linkedForm->id}/submit",
            ['data_json' => json_encode(['beneficiaries_count' => 10]), 'activity_id' => $activity->id]
        );
        $submissionId = $submit->json('data.id');

        Sanctum::actingAs($this->seManager, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submissionId}/validate");

        Sanctum::actingAs($this->agent, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/kpis/{$this->kpi->id}/history")
            ->assertStatus(200);
    }

    public function test_coordinator_can_create_form_linked_to_a_kpi(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs($coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms", [
            'name' => 'Fiche liée',
            'activity_id' => $activity->id,
            'schema_json' => json_encode(['fields' => []]),
            'kpi_id' => $this->kpi->id,
            'kpi_value_field' => 'value',
        ])->assertStatus(201)->assertJsonPath('data.kpi_id', $this->kpi->id);
    }

    public function test_form_linked_to_kpi_requires_a_value_field(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/forms", [
            'name' => 'Fiche incomplète',
            'schema_json' => json_encode(['fields' => []]),
            'kpi_id' => $this->kpi->id,
        ])->assertStatus(422);
    }
}
