<?php

namespace Tests\Feature\Api;

use App\Models\Organisation;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PersonalWorkspaceTest extends TestCase
{
    private User $user;
    private User $otherUser;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->user = User::factory()->create(['org_id' => $org->id]);
        $this->otherUser = User::factory()->create(['org_id' => $org->id]);
    }

    public function test_can_create_and_list_own_notes(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/notes', ['content' => 'Penser à relancer le bailleur'])
            ->assertStatus(201)
            ->assertJsonPath('data.content', 'Penser à relancer le bailleur');

        $this->getJson('/api/v1/notes')->assertStatus(200)->assertJsonCount(1, 'data');
    }

    public function test_notes_are_scoped_to_their_author(): void
    {
        $this->user->notes()->create(['content' => 'Note privée']);
        Sanctum::actingAs($this->otherUser, ['*']);

        $this->getJson('/api/v1/notes')->assertStatus(200)->assertJsonCount(0, 'data');
    }

    public function test_cannot_delete_another_users_note(): void
    {
        $note = $this->user->notes()->create(['content' => 'Note privée']);
        Sanctum::actingAs($this->otherUser, ['*']);

        $this->deleteJson("/api/v1/notes/{$note->id}")->assertStatus(403);
    }

    public function test_can_create_list_and_complete_personal_task(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $create = $this->postJson('/api/v1/personal-tasks', [
            'title' => 'Préparer la réunion hebdo',
            'due_date' => now()->addDays(2)->toDateString(),
        ])->assertStatus(201)->assertJsonPath('data.status', 'pending');

        $taskId = $create->json('data.id');

        $this->putJson("/api/v1/personal-tasks/{$taskId}", ['status' => 'completed'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'completed');

        $this->assertDatabaseHas('personal_tasks', ['id' => $taskId, 'status' => 'completed']);
    }

    public function test_rejects_a_personal_task_due_date_already_in_the_past(): void
    {
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/personal-tasks', [
            'title' => 'Tâche rétroactive',
            'due_date' => now()->subDay()->toDateString(),
        ])->assertStatus(422);
    }

    public function test_personal_tasks_are_scoped_to_their_owner(): void
    {
        $this->user->personalTasks()->create(['title' => 'Tâche privée']);
        Sanctum::actingAs($this->otherUser, ['*']);

        $this->getJson('/api/v1/personal-tasks')->assertStatus(200)->assertJsonCount(0, 'data');
    }

    public function test_cannot_update_another_users_task(): void
    {
        $task = $this->user->personalTasks()->create(['title' => 'Tâche privée']);
        Sanctum::actingAs($this->otherUser, ['*']);

        $this->putJson("/api/v1/personal-tasks/{$task->id}", ['title' => 'Modifié'])
            ->assertStatus(403);
    }
}
