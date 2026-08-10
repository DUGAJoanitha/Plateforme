<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\ActivityAttachment;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cahier des charges 5.13 "Partage fichiers" — pièces jointes attachées à
 * une activité (genuinely absent from the codebase before this: no
 * Document/File/Attachment model existed anywhere).
 */
class ActivityAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;
    private Activity $activity;
    private User $coordinator;
    private User $assignee;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator']);
        $this->assignee = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        $this->activity = Activity::factory()->create(['project_id' => $this->project->id]);
        $this->activity->assignees()->attach($this->assignee->id);
    }

    public function test_a_manager_can_upload_an_attachment(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $response = $this->postJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/attachments",
            ['file' => UploadedFile::fake()->create('cahier_des_charges.pdf', 500, 'application/pdf')]
        );

        $response->assertStatus(201)
            ->assertJsonPath('data.original_name', 'cahier_des_charges.pdf')
            ->assertJsonPath('data.uploader.id', $this->coordinator->id);

        $this->assertDatabaseHas('activity_attachments', [
            'activity_id' => $this->activity->id,
            'uploaded_by' => $this->coordinator->id,
        ]);
        Storage::disk('public')->assertExists(
            ActivityAttachment::first()->file_path
        );
    }

    public function test_an_assignee_can_also_upload_an_attachment(): void
    {
        Sanctum::actingAs($this->assignee, ['*']);

        $this->postJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/attachments",
            ['file' => UploadedFile::fake()->create('photo_terrain.jpg', 200, 'image/jpeg')]
        )->assertStatus(201);
    }

    public function test_an_unrelated_user_cannot_upload_an_attachment(): void
    {
        $outsider = User::factory()->create(['org_id' => $this->org->id, 'role' => 'field_agent']);
        Sanctum::actingAs($outsider, ['*']);

        $this->postJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/attachments",
            ['file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')]
        )->assertStatus(403);
    }

    public function test_rejects_a_disallowed_file_type(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/attachments",
            ['file' => UploadedFile::fake()->create('script.exe', 10, 'application/x-msdownload')]
        )->assertStatus(422);
    }

    public function test_lists_attachments_for_project_members(): void
    {
        ActivityAttachment::factory()->count(2)->create(['activity_id' => $this->activity->id]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->getJson("/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/attachments")
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_uploader_can_delete_their_own_attachment(): void
    {
        Sanctum::actingAs($this->assignee, ['*']);
        $uploadResponse = $this->postJson(
            "/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/attachments",
            ['file' => UploadedFile::fake()->create('mine.pdf', 10, 'application/pdf')]
        );
        $attachmentId = $uploadResponse->json('data.id');

        $this->deleteJson("/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/attachments/{$attachmentId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('activity_attachments', ['id' => $attachmentId]);
    }

    public function test_a_manager_can_delete_someone_elses_attachment(): void
    {
        $attachment = ActivityAttachment::factory()->create([
            'activity_id' => $this->activity->id,
            'uploaded_by' => $this->assignee->id,
        ]);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/attachments/{$attachment->id}")
            ->assertStatus(200);
    }

    public function test_a_non_uploader_non_manager_cannot_delete_an_attachment(): void
    {
        $attachment = ActivityAttachment::factory()->create([
            'activity_id' => $this->activity->id,
            'uploaded_by' => $this->coordinator->id,
        ]);
        Sanctum::actingAs($this->assignee, ['*']);

        $this->deleteJson("/api/v1/projects/{$this->project->id}/activities/{$this->activity->id}/attachments/{$attachment->id}")
            ->assertStatus(403);
    }

    public function test_cannot_access_attachments_of_an_activity_in_another_organisation(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);
        $otherActivity = Activity::factory()->create(['project_id' => $otherProject->id]);

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->getJson("/api/v1/projects/{$otherProject->id}/activities/{$otherActivity->id}/attachments")
            ->assertStatus(403);
    }
}
