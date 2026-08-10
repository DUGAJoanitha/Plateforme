<?php

namespace Tests\Feature\Api;

use App\Models\Notification;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_list_and_read_own_notifications(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);
        $notif = Notification::create(['user_id' => $user->id, 'type' => 'system_message', 'title' => 'T', 'body' => 'B']);

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/v1/notifications')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/notifications/unread-count')
            ->assertStatus(200)
            ->assertJsonPath('unread_count', 1);

        $this->postJson("/api/v1/notifications/{$notif->id}/read")->assertStatus(200);
        $this->assertNotNull($notif->fresh()->read_at);
    }

    public function test_user_cannot_read_another_users_notification(): void
    {
        $org = Organisation::factory()->create();
        $owner = User::factory()->create(['org_id' => $org->id]);
        $intruder = User::factory()->create(['org_id' => $org->id]);
        $notif = Notification::create(['user_id' => $owner->id, 'type' => 'system_message', 'title' => 'T', 'body' => 'B']);

        Sanctum::actingAs($intruder, ['*']);
        $this->postJson("/api/v1/notifications/{$notif->id}/read")->assertStatus(403);
    }

    public function test_can_filter_notifications_by_type_for_inbox_tabs(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);
        Notification::create(['user_id' => $user->id, 'type' => 'assigned', 'title' => 'A', 'body' => 'B']);
        Notification::create(['user_id' => $user->id, 'type' => 'mentioned', 'title' => 'C', 'body' => 'D']);

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/v1/notifications?type=assigned')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'assigned');
    }

    public function test_mark_all_read(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);
        Notification::create(['user_id' => $user->id, 'type' => 'system_message', 'title' => 'A', 'body' => 'B']);
        Notification::create(['user_id' => $user->id, 'type' => 'system_message', 'title' => 'C', 'body' => 'D']);

        Sanctum::actingAs($user, ['*']);
        $this->postJson('/api/v1/notifications/read-all')->assertStatus(200);

        $this->assertSame(0, $user->notifications()->whereNull('read_at')->count());
    }
}
