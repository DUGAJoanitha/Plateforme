<?php

namespace App\Events;

use App\Models\Notification;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Fired by NotificationService every time an in-app Notification row is
 * created (budget alert, KPI milestone, flagged submission, activity
 * assignment, etc. — all of it flows through that one service, see
 * NotificationService::notifyUser()). ShouldBroadcastNow, not ShouldBroadcast:
 * a notification the user is meant to see live shouldn't wait on a queue
 * worker cycle. The database row (via NotificationController) remains the
 * source of truth for history/unread-count — this is purely the live push.
 */
class NotificationCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Notification $notification)
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('user.'.$this->notification->user_id)];
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->notification->id,
            'type' => $this->notification->type,
            'title' => $this->notification->title,
            'body' => $this->notification->body,
            'link' => $this->notification->link,
            'data' => $this->notification->data_json,
            'created_at' => $this->notification->created_at?->toISOString(),
        ];
    }
}
