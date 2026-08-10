<?php

namespace App\Console\Commands;

use App\Models\Activity;
use App\Models\Notification;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Reminds responsible users of activities due within the next N days —
 * config('activities.reminder_days_before_deadline'), 3 by default (the
 * cahier des charges' own figure; previously hard-coded to 2 here).
 * Scheduled daily — see routes/console.php.
 */
class SendActivityReminders extends Command
{
    protected $signature = 'notifications:send-reminders';

    protected $description = 'Envoie des rappels pour les activités à échéance proche (Boîte de réception)';

    public function handle(NotificationService $notifications): int
    {
        $daysBeforeDeadline = config('activities.reminder_days_before_deadline', 3);

        $upcoming = Activity::whereNotIn('status', ['completed', 'cancelled'])
            ->whereNotNull('responsible_id')
            ->whereBetween('end_date', [now(), now()->addDays($daysBeforeDeadline)])
            ->with(['responsible', 'project'])
            ->get();

        $notified = 0;

        foreach ($upcoming as $activity) {
            if (!$activity->responsible || !$activity->project) {
                continue;
            }

            $alreadyNotifiedToday = Notification::where('user_id', $activity->responsible_id)
                ->where('type', 'reminder')
                ->whereJsonContains('data_json->activity_id', $activity->id)
                ->whereDate('created_at', now()->toDateString())
                ->exists();

            if ($alreadyNotifiedToday) {
                continue;
            }

            $notifications->notifyUser(
                $activity->responsible,
                'reminder',
                'Échéance proche',
                "L'activité \"{$activity->name}\" du projet \"{$activity->project->name}\" arrive à échéance le {$activity->end_date->toDateString()}.",
                "/projects/{$activity->project_id}",
                ['activity_id' => $activity->id, 'project_id' => $activity->project_id],
            );
            $notified++;
        }

        $this->info("{$notified} rappel(s) envoyé(s).");

        return self::SUCCESS;
    }
}
