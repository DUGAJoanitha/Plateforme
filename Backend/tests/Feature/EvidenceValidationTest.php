<?php

namespace Tests\Feature;

use App\Jobs\ValidateFieldSubmissionEvidenceJob;
use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\EvidenceValidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EvidenceValidationTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private FieldForm $form;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
        $this->form = FieldForm::create([
            'project_id' => $this->project->id,
            'name' => 'Fiche',
            'schema_json' => json_encode(['fields' => []]),
        ]);
        $this->agent = User::factory()->create(['org_id' => $org->id, 'role' => 'field_agent']);
    }

    public function test_submission_dispatches_evidence_validation_job(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson(
            "/api/v1/projects/{$this->project->id}/field/forms/{$this->form->id}/submit",
            ['data_json' => json_encode(['note' => 'ok'])]
        )->assertStatus(201);

        Queue::assertPushed(ValidateFieldSubmissionEvidenceJob::class);
    }

    public function test_out_of_bounds_gps_is_flagged(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'gps_lat' => 48.8566, // Paris — well outside the Togo bounding box
            'gps_lng' => 2.3522,
            'status' => 'pending',
        ]);

        $results = app(EvidenceValidationService::class)->evaluate($submission);
        $gpsCheck = collect($results)->firstWhere('check_type', 'gps_out_of_bounds');

        $this->assertSame('flagged', $gpsCheck['result']);
    }

    public function test_plausible_gps_is_not_flagged(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'gps_lat' => 6.13, // Lomé
            'gps_lng' => 1.22,
            'status' => 'pending',
        ]);

        $results = app(EvidenceValidationService::class)->evaluate($submission);
        $gpsCheck = collect($results)->firstWhere('check_type', 'gps_out_of_bounds');

        $this->assertSame('pass', $gpsCheck['result']);
    }

    public function test_duplicate_photo_hash_across_submissions_is_flagged(): void
    {
        $hash = hash('sha256', 'same-photo-bytes');

        $first = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'visit 1']),
            'photo_hashes' => [$hash],
            'status' => 'pending',
        ]);

        $second = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'visit 2 — reused photo']),
            'photo_hashes' => [$hash],
            'status' => 'pending',
        ]);

        $results = app(EvidenceValidationService::class)->evaluate($second->fresh());
        $duplicateCheck = collect($results)->firstWhere('check_type', 'duplicate_photo');

        $this->assertSame('flagged', $duplicateCheck['result']);
        $this->assertContains($first->id, $duplicateCheck['details']['submission_ids']);
    }

    /**
     * Deliberately project-wide, not per-agent: the same photo reused by two
     * different agents on two different visits is exactly the fraud pattern
     * this check exists to catch (cahier des charges example).
     */
    public function test_duplicate_photo_check_catches_reuse_across_different_agents(): void
    {
        $hash = hash('sha256', 'same-photo-bytes');
        $otherAgent = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'field_agent']);

        $first = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'visit 1']),
            'photo_hashes' => [$hash],
            'status' => 'pending',
        ]);

        $second = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $otherAgent->id,
            'data_json' => json_encode(['note' => 'visit 2 — different agent, reused photo']),
            'photo_hashes' => [$hash],
            'status' => 'pending',
        ]);

        $results = app(EvidenceValidationService::class)->evaluate($second->fresh());
        $duplicateCheck = collect($results)->firstWhere('check_type', 'duplicate_photo');

        $this->assertSame('flagged', $duplicateCheck['result']);
        $this->assertContains($first->id, $duplicateCheck['details']['submission_ids']);
    }

    public function test_gps_bounds_are_configurable_per_project(): void
    {
        // Well inside the default Togo box, but outside this project's own configured zone.
        $this->project->update([
            'reference_lat_min' => 1.0,
            'reference_lat_max' => 2.0,
            'reference_lng_min' => 1.0,
            'reference_lng_max' => 2.0,
        ]);

        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'gps_lat' => 6.13, // Lomé — inside the default Togo box, outside this project's zone
            'gps_lng' => 1.22,
            'status' => 'pending',
        ]);

        $results = app(EvidenceValidationService::class)->evaluate($submission);
        $gpsCheck = collect($results)->firstWhere('check_type', 'gps_out_of_bounds');

        $this->assertSame('flagged', $gpsCheck['result']);
    }

    public function test_gps_check_is_disabled_when_all_reference_bounds_are_null(): void
    {
        $this->project->update([
            'reference_lat_min' => null,
            'reference_lat_max' => null,
            'reference_lng_min' => null,
            'reference_lng_max' => null,
        ]);

        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'gps_lat' => 48.8566, // Paris — would be flagged under any normal zone
            'gps_lng' => 2.3522,
            'status' => 'pending',
        ]);

        $results = app(EvidenceValidationService::class)->evaluate($submission);
        $gpsCheck = collect($results)->firstWhere('check_type', 'gps_out_of_bounds');

        $this->assertSame('pass', $gpsCheck['result']);
    }

    // ── EXIF metadata check (Priority 3) ────────────────────────────────
    // evaluateExifMetadata() is exercised directly with a synthetic EXIF
    // array — a real JPEG fixture carrying embedded EXIF tags isn't needed
    // to test the comparison logic itself.

    public function test_exif_consistent_with_declared_data_passes(): void
    {
        $capturedAt = \Illuminate\Support\Carbon::parse('2026-07-20 10:00:00');
        $exif = [
            'DateTimeOriginal' => '2026:07:20 10:05:00',
            'GPSLatitude' => ['6/1', '13/1', '0/1'],
            'GPSLatitudeRef' => 'N',
            'GPSLongitude' => ['1/1', '13/1', '0/1'],
            'GPSLongitudeRef' => 'E',
        ];

        $result = app(EvidenceValidationService::class)->evaluateExifMetadata($exif, $capturedAt, 6.2167, 1.2167);

        $this->assertSame('metadata_inconsistency', $result['check_type']);
        $this->assertSame('pass', $result['result']);
    }

    public function test_exif_inconsistent_date_is_flagged(): void
    {
        $capturedAt = \Illuminate\Support\Carbon::parse('2026-07-20 10:00:00');
        $exif = [
            // Embedded capture date is 10 days off from what the agent declared.
            'DateTimeOriginal' => '2026:07:10 10:05:00',
        ];

        $result = app(EvidenceValidationService::class)->evaluateExifMetadata($exif, $capturedAt, null, null);

        $this->assertSame('flagged', $result['result']);
        $this->assertContains('date', $result['details']['mismatches']);
    }

    public function test_exif_inconsistent_gps_is_flagged(): void
    {
        $exif = [
            'DateTimeOriginal' => '2026:07:20 10:05:00',
            // Embedded GPS is Paris, declared GPS below is Lomé.
            'GPSLatitude' => ['48/1', '51/1', '0/1'],
            'GPSLatitudeRef' => 'N',
            'GPSLongitude' => ['2/1', '21/1', '0/1'],
            'GPSLongitudeRef' => 'E',
        ];

        $result = app(EvidenceValidationService::class)->evaluateExifMetadata(
            $exif,
            \Illuminate\Support\Carbon::parse('2026-07-20 10:00:00'),
            6.2167,
            1.2167
        );

        $this->assertSame('flagged', $result['result']);
        $this->assertContains('gps', $result['details']['mismatches']);
    }

    public function test_absent_exif_produces_a_warning_not_a_flag(): void
    {
        $result = app(EvidenceValidationService::class)->evaluateExifMetadata(null, now(), 6.2, 1.2);

        $this->assertSame('metadata_inconsistency', $result['check_type']);
        $this->assertSame('warning', $result['result']);
    }

    public function test_submission_without_any_photo_passes_the_metadata_check_by_default(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'status' => 'pending',
        ]);

        $results = app(EvidenceValidationService::class)->evaluate($submission);
        $metadataCheck = collect($results)->firstWhere('check_type', 'metadata_inconsistency');

        $this->assertSame('pass', $metadataCheck['result']);
    }

    public function test_job_persists_fraud_check_results_flags_submission_and_notifies_oversight_roles(): void
    {
        $coordinator = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'coordinator']);

        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'gps_lat' => 48.8566,
            'gps_lng' => 2.3522,
            'status' => 'pending',
        ]);

        (new ValidateFieldSubmissionEvidenceJob($submission->id))->handle(
            app(EvidenceValidationService::class),
            app(\App\Services\NotificationService::class)
        );

        $submission->refresh();
        $this->assertSame('flagged_fraud', $submission->status);
        $this->assertDatabaseHas('fraud_check_results', [
            'field_submission_id' => $submission->id,
            'check_type' => 'gps_out_of_bounds',
            'result' => 'flagged',
        ]);
        $this->assertDatabaseHas('fraud_check_results', [
            'field_submission_id' => $submission->id,
            'check_type' => 'duplicate_photo',
            'result' => 'pass',
        ]);
        $notification = \App\Models\Notification::where('user_id', $coordinator->id)->where('type', 'system_message')->first();
        $this->assertNotNull($notification);
        $this->assertSame("/field/review?project={$this->project->id}&submission={$submission->id}", $notification->link);
    }

    public function test_clean_submission_is_not_flagged_and_stays_pending(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'gps_lat' => 6.13,
            'gps_lng' => 1.22,
            'status' => 'pending',
        ]);

        (new ValidateFieldSubmissionEvidenceJob($submission->id))->handle(
            app(EvidenceValidationService::class),
            app(\App\Services\NotificationService::class)
        );

        $this->assertSame('pending', $submission->fresh()->status);
    }

    public function test_flagged_fraud_submission_cannot_be_validated_directly(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'status' => 'flagged_fraud',
        ]);

        $coordinator = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/validate")
            ->assertStatus(422);
    }

    public function test_coordinator_can_clear_a_fraud_flag_with_justification_then_normal_validation_resumes(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'status' => 'flagged_fraud',
        ]);

        $coordinator = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/clear-flag", [
            'justification' => 'Vérifié sur place, fausse alerte GPS.',
        ])->assertStatus(200)->assertJsonPath('data.status', 'pending');

        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/validate")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'validated');
    }

    public function test_clear_flag_requires_a_justification(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'status' => 'flagged_fraud',
        ]);

        $coordinator = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/clear-flag", [])
            ->assertStatus(422);
    }

    public function test_clear_flag_is_restricted_to_coordinator_and_se_manager(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'status' => 'flagged_fraud',
        ]);

        foreach (['super_admin', 'field_agent', 'accountant', 'partner'] as $role) {
            $user = User::factory()->create(['org_id' => $this->project->org_id, 'role' => $role]);
            Sanctum::actingAs($user, ['*']);

            $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/clear-flag", [
                'justification' => 'Test justification longue.',
            ])->assertStatus(403);
        }
    }

    public function test_clear_flag_rejects_a_submission_that_is_not_flagged(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'status' => 'pending',
        ]);

        $coordinator = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/field/submissions/{$submission->id}/clear-flag", [
            'justification' => 'Test justification longue.',
        ])->assertStatus(422);
    }
}
