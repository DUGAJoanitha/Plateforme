<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\Project;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Project-level counterpart to ScanOverdueActivities — a project whose
 * end_date has passed while its status is still active/planning/on_hold
 * currently raises no alert of any kind; only its individual activities'
 * own overdue status is ever surfaced. Notifies every coordinator/se_manager
 * in the project's organisation (same org-wide audience as the activity
 * scan). Scheduled daily — see routes/console.php.
 */
class ScanOverdueProjects extends Command
{
    protected $signature = 'notifications:scan-overdue-projects';

    protected $description = 'Notifie les responsables des projets en retard (Boîte de réception)';

    public function handle(NotificationService $notifications): int
    {
        $overdue = Project::whereNotIn('status', ['completed', 'cancelled'])
            ->whereDate('end_date', '<', now())
            ->get();

        $notified = 0;

        foreach ($overdue as $project) {
            $managers = User::where('org_id', $project->org_id)
                ->whereIn('role', ['coordinator', 'se_manager'])
                ->where('is_active', true)
                ->get();

            foreach ($managers as $manager) {
                $alreadyNotifiedToday = Notification::where('user_id', $manager->id)
                    ->where('type', 'overdue')
                    ->whereJsonContains('data_json->project_id', $project->id)
                    ->whereDate('created_at', now()->toDateString())
                    ->exists();

                if ($alreadyNotifiedToday) {
                    continue;
                }

                $notifications->notifyUser(
                    $manager,
                    'overdue',
                    'Projet en retard',
                    "Le projet \"{$project->name}\" a dépassé sa date de fin prévue ({$project->end_date->toDateString()}) sans être clôturé.",
                    "/projects/{$project->id}",
                    ['project_id' => $project->id],
                );
                $notified++;
            }
        }

        $this->info("{$notified} notification(s) de retard de projet envoyée(s).");

        return self::SUCCESS;
    }
}
