<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\Project;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Project-level counterpart to SendActivityReminders — that command only
 * ever looks at Activity.end_date, nothing scans Project.end_date itself,
 * so a whole project could sail past its own deadline with every individual
 * activity reminder having fired and nobody ever told "the project itself
 * is due soon". Reminds every coordinator/se_manager in the project's
 * organisation (same org-wide audience convention as ScanOverdueActivities'
 * notifyManagers() — coordinator/se_manager already have org-wide project
 * access via AuthorizesOrganisation::authorizeProject(), unlike partner).
 * Scheduled daily — see routes/console.php.
 */
class SendProjectDeadlineReminders extends Command
{
    protected $signature = 'notifications:send-project-reminders';

    protected $description = 'Envoie des rappels pour les projets à échéance proche (Boîte de réception)';

    public function handle(NotificationService $notifications): int
    {
        $daysBeforeDeadline = config('projects.reminder_days_before_deadline', 14);

        $upcoming = Project::whereNotIn('status', ['completed', 'cancelled'])
            ->whereBetween('end_date', [now(), now()->addDays($daysBeforeDeadline)])
            ->get();

        $notified = 0;

        foreach ($upcoming as $project) {
            $managers = User::where('org_id', $project->org_id)
                ->whereIn('role', ['coordinator', 'se_manager'])
                ->where('is_active', true)
                ->get();

            foreach ($managers as $manager) {
                $alreadyNotifiedToday = Notification::where('user_id', $manager->id)
                    ->where('type', 'reminder')
                    ->whereJsonContains('data_json->project_id', $project->id)
                    ->whereDate('created_at', now()->toDateString())
                    ->exists();

                if ($alreadyNotifiedToday) {
                    continue;
                }

                $notifications->notifyUser(
                    $manager,
                    'reminder',
                    'Échéance de projet proche',
                    "Le projet \"{$project->name}\" arrive à échéance le {$project->end_date->toDateString()}.",
                    "/projects/{$project->id}",
                    ['project_id' => $project->id],
                );
                $notified++;
            }
        }

        $this->info("{$notified} rappel(s) de projet envoyé(s).");

        return self::SUCCESS;
    }
}
