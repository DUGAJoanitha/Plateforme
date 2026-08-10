<?php

namespace Tests\Unit\Events;

use App\Events\NotificationCreated;
use App\Models\Notification;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reverb Priority 3: the broadcast payload/channel contract, independent of
 * which broadcaster driver is active — the full request-level dispatch is
 * exercised indirectly by every test that calls NotificationService (BROADCAST_
 * CONNECTION=log in phpunit.xml, so it never hits a real Reverb/Pusher server).
 */
class NotificationCreatedTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::factory()->create(['org_id' => Organisation::factory()->create()->id]);
    }

    public function test_broadcasts_on_the_owning_users_private_channel(): void
    {
        $user = $this->makeUser();
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'budget_alert',
            'title' => 'Seuil dépassé',
            'body' => 'Le budget du projet X a dépassé 80%.',
        ]);

        $event = new NotificationCreated($notification);
        $channels = $event->broadcastOn();

        $this->assertCount(1, $channels);
        $this->assertInstanceOf(PrivateChannel::class, $channels[0]);
        $this->assertSame("private-user.{$user->id}", $channels[0]->name);
    }

    public function test_broadcast_payload_matches_the_notification(): void
    {
        $user = $this->makeUser();
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'risk_alert',
            'title' => 'Soumission suspecte',
            'body' => 'Une soumission a été signalée pour fraude potentielle.',
            'link' => '/field/submissions/99',
        ]);

        $payload = (new NotificationCreated($notification))->broadcastWith();

        $this->assertSame($notification->id, $payload['id']);
        $this->assertSame('risk_alert', $payload['type']);
        $this->assertSame('Soumission suspecte', $payload['title']);
        $this->assertSame('/field/submissions/99', $payload['link']);
    }

    public function test_broadcast_event_name_is_notification_created(): void
    {
        $user = $this->makeUser();
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'system_message',
            'title' => 'x',
            'body' => 'x',
        ]);

        $this->assertSame('notification.created', (new NotificationCreated($notification))->broadcastAs());
    }
}
