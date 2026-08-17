<?php

namespace Tests\Feature;

use App\Models\FieldForm;
use App\Models\FieldSubmission;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\AIService;
use App\Services\EvidenceValidationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Three additions to "5.8 Validation IA des preuves terrain" / "5.7 Collecte
 * mobile" beyond the original rule-based pipeline:
 * 1. A genuine AI vision check (the section is named "IA" but every existing
 *    check was pure rule-based — hash equality, GPS distance, EXIF delta).
 * 2. Signature integrity (sha256 at submission time, re-verified against the
 *    stored file) — "signature numérique" was previously just an image blob.
 * 3. syncBatch no longer bypasses evidence requirements / the fraud pipeline
 *    for forms that need a photo/signature/GPS.
 */
class FieldEvidenceEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private FieldForm $form;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->form = FieldForm::create([
            'project_id' => $this->project->id,
            'name' => 'Fiche',
            'schema_json' => json_encode(['fields' => []]),
        ]);
        $this->agent = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
    }

    // ── AI vision check ─────────────────────────────────────────────────

    private function submissionWithPhoto(): FieldSubmission
    {
        Storage::fake('public');
        $path = UploadedFile::fake()->image('photo.jpg', 200, 200)->store('field-submissions', 'public');

        return FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'photos_json' => json_encode([$path]),
            'status' => 'pending',
        ]);
    }

    public function test_visual_analysis_flags_a_suspicious_photo(): void
    {
        config(['services.gemini.key' => 'test-key', 'services.openai.key' => null]);
        $this->app->forgetInstance(AIService::class);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => '{"verdict": "suspect", "raison": "Scène sans rapport avec une activité terrain"}']]]]],
                'usageMetadata' => ['totalTokenCount' => 50],
            ], 200),
        ]);

        $submission = $this->submissionWithPhoto();
        $results = app(EvidenceValidationService::class)->evaluate($submission);
        $visualCheck = collect($results)->firstWhere('check_type', 'ai_visual_analysis');

        $this->assertSame('flagged', $visualCheck['result']);
        $this->assertStringContainsString('Scène sans rapport', $visualCheck['details']['message']);
        $this->assertSame('flagged', $submission->fresh()->ai_flags['result']);
    }

    public function test_visual_analysis_passes_a_plausible_photo(): void
    {
        config(['services.gemini.key' => 'test-key', 'services.openai.key' => null]);
        $this->app->forgetInstance(AIService::class);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => '{"verdict": "plausible", "raison": null}']]]]],
                'usageMetadata' => ['totalTokenCount' => 40],
            ], 200),
        ]);

        $submission = $this->submissionWithPhoto();
        $results = app(EvidenceValidationService::class)->evaluate($submission);
        $visualCheck = collect($results)->firstWhere('check_type', 'ai_visual_analysis');

        $this->assertSame('pass', $visualCheck['result']);
    }

    /**
     * A network failure or an unparseable AI response must never FLAG a
     * submission — the AI call failing is an infrastructure problem, not a
     * fraud signal. It must also never silently report 'pass' though: that
     * would tell a reviewer the photo was actually checked and came back
     * clean, when no check happened at all (this is what previously hid a
     * Gemini quota outage from every reviewer — see AIService::
     * analyzePhotoPlausibility()). 'warning' says so honestly instead.
     */
    public function test_visual_analysis_reports_unavailable_instead_of_a_false_pass_when_the_ai_call_fails(): void
    {
        config(['services.gemini.key' => 'test-key', 'services.openai.key' => null]);
        $this->app->forgetInstance(AIService::class);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([], 500),
        ]);

        $submission = $this->submissionWithPhoto();
        $results = app(EvidenceValidationService::class)->evaluate($submission);
        $visualCheck = collect($results)->firstWhere('check_type', 'ai_visual_analysis');

        $this->assertSame('warning', $visualCheck['result']);
        $this->assertNotEmpty($visualCheck['details']['message']);
    }

    public function test_visual_analysis_is_skipped_without_a_photo(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'status' => 'pending',
        ]);

        $results = app(EvidenceValidationService::class)->evaluate($submission);
        $visualCheck = collect($results)->firstWhere('check_type', 'ai_visual_analysis');

        $this->assertSame('pass', $visualCheck['result']);
    }

    // ── Signature integrity ──────────────────────────────────────────────

    public function test_signature_hash_is_computed_at_submission(): void
    {
        Sanctum::actingAs($this->agent, ['*']);

        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/field/forms/{$this->form->id}/submit",
            [
                'data_json' => json_encode(['note' => 'x']),
                'signature' => UploadedFile::fake()->image('signature.png', 100, 50),
            ]
        );

        $response->assertStatus(201);
        $submission = FieldSubmission::findOrFail($response->json('submission_id'));

        $this->assertNotNull($submission->signature_hash);
        $this->assertTrue($submission->verifySignatureIntegrity());
        $this->assertTrue($response->json('data.signature_verified'));
    }

    public function test_signature_integrity_check_detects_a_tampered_file(): void
    {
        Sanctum::actingAs($this->agent, ['*']);

        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/field/forms/{$this->form->id}/submit",
            [
                'data_json' => json_encode(['note' => 'x']),
                'signature' => UploadedFile::fake()->image('signature.png', 100, 50),
            ]
        );
        $submission = FieldSubmission::findOrFail($response->json('submission_id'));

        // Simulate the stored file being swapped after the fact.
        Storage::disk('public')->put($submission->signature_url, 'tampered-bytes');

        $this->assertFalse($submission->fresh()->verifySignatureIntegrity());
    }

    public function test_signature_integrity_is_null_without_a_signature(): void
    {
        $submission = FieldSubmission::create([
            'form_id' => $this->form->id,
            'agent_id' => $this->agent->id,
            'data_json' => json_encode(['note' => 'x']),
            'status' => 'pending',
        ]);

        $this->assertNull($submission->verifySignatureIntegrity());
    }

    // ── syncBatch evidence enforcement ───────────────────────────────────

    public function test_sync_batch_rejects_a_form_requiring_a_photo(): void
    {
        $form = FieldForm::create([
            'project_id' => $this->project->id,
            'name' => 'Fiche avec photo',
            'schema_json' => json_encode(['fields' => []]),
            'requires_photo' => true,
        ]);
        Sanctum::actingAs($this->agent, ['*']);

        $response = $this->postJson('/api/v1/field/sync-batch', [
            'submissions' => [['form_id' => $form->id, 'data_json' => json_encode(['note' => 'x'])]],
        ]);

        $response->assertStatus(200)->assertJsonPath('synced_count', 0);
        $this->assertNotEmpty($response->json('errors'));
        $this->assertDatabaseCount('field_submissions', 0);
    }

    public function test_sync_batch_rejects_a_form_requiring_gps_without_coordinates(): void
    {
        $form = FieldForm::create([
            'project_id' => $this->project->id,
            'name' => 'Fiche avec GPS',
            'schema_json' => json_encode(['fields' => []]),
            'requires_gps' => true,
        ]);
        Sanctum::actingAs($this->agent, ['*']);

        $response = $this->postJson('/api/v1/field/sync-batch', [
            'submissions' => [['form_id' => $form->id, 'data_json' => json_encode(['note' => 'x'])]],
        ]);

        $response->assertStatus(200)->assertJsonPath('synced_count', 0);
        $this->assertNotEmpty($response->json('errors'));
    }

    public function test_sync_batch_still_accepts_a_form_with_no_evidence_requirements(): void
    {
        Sanctum::actingAs($this->agent, ['*']);

        $response = $this->postJson('/api/v1/field/sync-batch', [
            'submissions' => [['form_id' => $this->form->id, 'data_json' => json_encode(['note' => 'x'])]],
        ]);

        $response->assertStatus(200)->assertJsonPath('synced_count', 1);
        $this->assertDatabaseHas('field_submissions', ['form_id' => $this->form->id, 'status' => 'synced']);
    }

    public function test_sync_batch_dispatches_the_fraud_detection_job(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        Sanctum::actingAs($this->agent, ['*']);

        $this->postJson('/api/v1/field/sync-batch', [
            'submissions' => [['form_id' => $this->form->id, 'data_json' => json_encode(['note' => 'x'])]],
        ])->assertStatus(200);

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ValidateFieldSubmissionEvidenceJob::class);
    }
}
