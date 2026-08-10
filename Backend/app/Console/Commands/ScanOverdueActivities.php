<?php

namespace App\Console\Commands;

use App\Models\Activity;
use App\Models\Notification;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Scans for activities that just became overdue and raises an "overdue"
 * Inbox notification for their responsible (assignee) AND for the
 * coordinator/responsable S&E — the manager needs to know too, so they can
 * relancer (follow up with) whoever is actually supposed to do the work,
 * not just leave the assignee to notice on their own. Scheduled daily — see
 * routes/console.php.
 */
class ScanOverdueActivities extends Command
{
    protected $signature = 'notifications:scan-overdue';

    protected $description = 'Notifie les responsables des activités en retard (Boîte de réception)';

    public function handle(NotificationService $notifications): int
    {
        $overdue = Activity::whereNotIn('status', ['completed', 'cancelled'])
            ->whereNotNull('responsible_id')
            ->whereDate('end_date', '<', now())
            ->with(['responsible', 'project'])
            ->get();

        $notified = 0;

        foreach ($overdue as $activity) {
            if (!$activity->responsible || !$activity->project) {
                continue;
            }

            // Avoid re-notifying every run: skip if an unread overdue notification
            // for this same activity was already raised today.
            $alreadyNotifiedToday = Notification::where('user_id', $activity->responsible_id)
                ->where('type', 'overdue')
                ->whereJsonContains('data_json->activity_id', $activity->id)
                ->whereDate('created_at', now()->toDateString())
                ->exists();

            if (!$alreadyNotifiedToday) {
                $notifications->notifyUser(
                    $activity->responsible,
                    'overdue',
                    'Activité en retard',
                    "L'activité \"{$activity->name}\" du projet \"{$activity->project->name}\" est en retard.",
                    "/projects/{$activity->project_id}",
                    ['activity_id' => $activity->id, 'project_id' => $activity->project_id],
                );
                $notified++;
            }

            $notified += $this->notifyManagers($notifications, $activity);
        }

        $this->info("{$notified} notification(s) de retard envoyée(s).");

        return self::SUCCESS;
    }

    /**
     * Same daily dedup as the assignee notification above, but per-manager
     * (whereJsonContains + whereDate), since notifyOrgRoles fans out to
     * every coordinator/se_manager in the org individually.
     */
    private function notifyManagers(NotificationService $notifications, Activity $activity): int
    {
        $managers = User::where('org_id', $activity->project->org_id)
            ->whereIn('role', ['coordinator', 'se_manager'])
            ->where('is_active', true)
            ->get();

        $sent = 0;

        foreach ($managers as $manager) {
            $alreadyNotifiedToday = Notification::where('user_id', $manager->id)
                ->where('type', 'overdue')
                ->whereJsonContains('data_json->activity_id', $activity->id)
                ->whereDate('created_at', now()->toDateString())
                ->exists();

            if ($alreadyNotifiedToday) {
                continue;
            }

            $notifications->notifyUser(
                $manager,
                'overdue',
                'Activité en retard — relance nécessaire',
                "L'activité \"{$activity->name}\" du projet \"{$activity->project->name}\", assignée à {$activity->responsible->name}, est en retard. Une relance est nécessaire.",
                "/projects/{$activity->project_id}",
                ['activity_id' => $activity->id, 'project_id' => $activity->project_id],
            );
            $sent++;
        }

        return $sent;
    }
}
