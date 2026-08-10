<?php

namespace App\Console\Commands;

use App\Models\Activity;
use App\Models\Notification;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * "KPI Activités & Délais" alert: an activity with no update (progress or
 * status change — updated_at moves on either) in the last 14 days, whether
 * or not it's past its deadline. Distinct from ScanOverdueActivities, which
 * only fires once the end_date has actually passed. Scheduled daily — see
 * routes/console.php.
 */
class ScanStaleActivities extends Command
{
    protected $signature = 'notifications:scan-stale';

    protected $description = "Notifie les responsables/assigné(e)s des activités sans mise à jour depuis 14 jours";

    public function handle(NotificationService $notifications): int
    {
        $stale = Activity::whereNotIn('status', ['completed', 'cancelled'])
            ->where('updated_at', '<', now()->subDays(14))
            ->with(['responsible', 'assignees', 'project'])
            ->get();

        $notified = 0;

        foreach ($stale as $activity) {
            if (!$activity->project) {
                continue;
            }

            $recipients = $activity->assignees
                ->push($activity->responsible)
                ->filter()
                ->unique('id');

            foreach ($recipients as $user) {
                // Weekly dedup (not daily like scan-overdue): a stale activity
                // stays stale for a long stretch if truly abandoned — renotifying
                // every single day would just be noise.
                $alreadyNotifiedThisWeek = Notification::where('user_id', $user->id)
                    ->where('type', 'stale_activity')
                    ->whereJsonContains('data_json->activity_id', $activity->id)
                    ->where('created_at', '>=', now()->subDays(7))
                    ->exists();

                if ($alreadyNotifiedThisWeek) {
                    continue;
                }

                $notifications->notifyUser(
                    $user,
                    'stale_activity',
                    'Activité sans mise à jour depuis 14 jours',
                    "L'activité \"{$activity->name}\" du projet \"{$activity->project->name}\" n'a reçu aucune mise à jour depuis 14 jours.",
                    "/projects/{$activity->project_id}",
                    ['activity_id' => $activity->id, 'project_id' => $activity->project_id],
                );
                $notified++;
            }
        }

        $this->info("{$notified} notification(s) de stagnation envoyée(s).");

        return self::SUCCESS;
    }
}
