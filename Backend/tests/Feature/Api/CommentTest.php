<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Notification;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CommentTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;
    private User $coordinator;
    private User $fieldAgent;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $org->id]);
        $this->coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        $this->fieldAgent = User::factory()->create(['org_id' => $org->id, 'role' => 'field_agent']);
    }

    public function test_can_post_and_list_project_comment(): void
    {
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/comments", ['content' => 'Bonjour équipe'])
            ->assertStatus(201)
            ->assertJsonPath('data.content', 'Bonjour équipe')
            ->assertJsonPath('data.author.id', $this->coordinator->id);

        Sanctum::actingAs($this->fieldAgent, ['*']);
        $this->getJson("/api/v1/projects/{$this->project->id}/comments")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_can_post_activity_comment(): void
    {
        $activity = Activity::factory()->create(['project_id' => $this->project->id]);
        Sanctum::actingAs($this->fieldAgent, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/comments", ['content' => 'Statut mis à jour'])
            ->assertStatus(201);

        $this->getJson("/api/v1/projects/{$this->project->id}/activities/{$activity->id}/comments")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_author_can_delete_own_comment_but_others_cannot(): void
    {
        Sanctum::actingAs($this->fieldAgent, ['*']);
        $post = $this->postJson("/api/v1/projects/{$this->project->id}/comments", ['content' => 'x']);
        $commentId = $post->json('data.id');

        // Another non-privileged user cannot delete
        $otherAgent = User::factory()->create(['org_id' => $this->project->org_id, 'role' => 'field_agent']);
        Sanctum::actingAs($otherAgent, ['*']);
        $this->deleteJson("/api/v1/comments/{$commentId}")->assertStatus(403);

        // Author can delete their own
        Sanctum::actingAs($this->fieldAgent, ['*']);
        $this->deleteJson("/api/v1/comments/{$commentId}")->assertStatus(200);
    }

    public function test_coordinator_can_delete_any_comment(): void
    {
        Sanctum::actingAs($this->fieldAgent, ['*']);
        $post = $this->postJson("/api/v1/projects/{$this->project->id}/comments", ['content' => 'x']);
        $commentId = $post->json('data.id');

        Sanctum::actingAs($this->coordinator, ['*']);
        $this->deleteJson("/api/v1/comments/{$commentId}")->assertStatus(200);
    }

    /**
     * The notification link used to be "/projects?comment={id}" — pointing
     * at the projects LIST with a query param the frontend never read.
     * It must point at the project's own page, deep-linked to the
     * Discussion card so a mentioned/notified user lands on the thread.
     */
    public function test_mention_notification_link_points_to_the_project_discussion_section(): void
    {
        $mentioned = User::factory()->create(['org_id' => $this->project->org_id, 'name' => 'Koffi Agent']);
        Sanctum::actingAs($this->coordinator, ['*']);

        $this->postJson("/api/v1/projects/{$this->project->id}/comments", [
            'content' => 'Merci @Koffi de vérifier le stock.',
        ])->assertStatus(201);

        $notification = Notification::where('user_id', $mentioned->id)->where('type', 'mentioned')->first();
        $this->assertNotNull($notification);
        $this->assertSame("/projects/{$this->project->id}#comments", $notification->link);
    }

    public function test_shared_update_notification_link_points_to_the_project_discussion_section(): void
    {
        // fieldAgent posts first — becomes a "prior participant" of the thread.
        Sanctum::actingAs($this->fieldAgent, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/comments", ['content' => 'Première mise à jour.']);

        // coordinator replies — fieldAgent should get a "shared" notification.
        Sanctum::actingAs($this->coordinator, ['*']);
        $this->postJson("/api/v1/projects/{$this->project->id}/comments", ['content' => 'Merci pour le retour.']);

        $notification = Notification::where('user_id', $this->fieldAgent->id)->where('type', 'shared')->first();
        $this->assertNotNull($notification);
        $this->assertSame("/projects/{$this->project->id}#comments", $notification->link);
    }

    public function test_cannot_comment_on_other_org_project(): void
    {
        $otherProject = Project::factory()->create(['org_id' => Organisation::factory()->create()->id]);
        Sanctum::actingAs($this->fieldAgent, ['*']);

        $this->postJson("/api/v1/projects/{$otherProject->id}/comments", ['content' => 'x'])
            ->assertStatus(403);
    }
}
