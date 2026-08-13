<?php

namespace App\Events;

use App\Models\Activity;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Plan §4.3 — live push of an activity's progress bar moving, independent
 * of whether that change also produced a Notification row (most progress
 * ticks don't — see NotificationCreated for the notification-feed event).
 * ShouldBroadcastNow, matching NotificationCreated's own reasoning: this
 * environment has QUEUE_CONNECTION=database with no guaranteed worker
 * running, so a queued ShouldBroadcast event could sit unprocessed
 * indefinitely instead of actually reaching a live-open project page.
 */
class ActivityProgressUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Activity $activity)
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('project.'.$this->activity->project_id)];
    }

    public function broadcastAs(): string
    {
        return 'activity.progress-updated';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->activity->id,
            'project_id' => $this->activity->project_id,
            'progress' => $this->activity->progress,
            'status' => $this->activity->status,
        ];
    }
}
