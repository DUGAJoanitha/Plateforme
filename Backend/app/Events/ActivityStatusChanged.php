<?php

namespace App\Events;

use App\Models\Activity;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Plan §4.3 — live push when an activity's status column itself changes
 * (pending → in_progress → awaiting_validation → completed/cancelled/
 * blocked), so a Gantt chart or activity list open on another screen
 * updates without a manual reload. Separate from ActivityProgressUpdated:
 * a status transition is a discrete, meaningful event worth its own name
 * on the wire, even though both ship the same two fields today.
 * ShouldBroadcastNow — see ActivityProgressUpdated for why.
 */
class ActivityStatusChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Activity $activity, public string $previousStatus)
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('project.'.$this->activity->project_id)];
    }

    public function broadcastAs(): string
    {
        return 'activity.status-changed';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->activity->id,
            'project_id' => $this->activity->project_id,
            'status' => $this->activity->status,
            'previous_status' => $this->previousStatus,
            'progress' => $this->activity->progress,
        ];
    }
}
