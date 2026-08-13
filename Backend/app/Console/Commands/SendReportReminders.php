<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\Report;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Reminds the user who requested a Report that its due date is within the
 * next N days — config('reports.reminder_days_before_deadline'), 3 by default
 * (same figure as activities, per the cahier des charges).
 * A dedicated command (rather than growing SendActivityReminders) keeps the
 * existing, working activity flow untouched. Scheduled daily — see
 * routes/console.php.
 */
class SendReportReminders extends Command
{
    protected $signature = 'reports:send-reminders';

    protected $description = 'Envoie des rappels pour les rapports à échéance proche (Boîte de réception)';

    public function handle(NotificationService $notifications): int
    {
        $daysBeforeDeadline = config('reports.reminder_days_before_deadline', 3);

        $upcoming = Report::where('status', '!=', 'generated')
            ->whereNotNull('user_id')
            ->whereNotNull('due_date')
            ->whereBetween('due_date', [now()->toDateString(), now()->addDays($daysBeforeDeadline)->toDateString()])
            ->with(['user', 'project'])
            ->get();

        $notified = 0;

        foreach ($upcoming as $report) {
            if (!$report->user || !$report->project) {
                continue;
            }

            $alreadyNotifiedToday = Notification::where('user_id', $report->user_id)
                ->where('type', 'reminder')
                ->whereJsonContains('data_json->report_id', $report->id)
                ->whereDate('created_at', now()->toDateString())
                ->exists();

            if ($alreadyNotifiedToday) {
                continue;
            }

            $notifications->notifyUser(
                $report->user,
                'reminder',
                'Échéance de rapport',
                "Le rapport \"{$report->title}\" du projet \"{$report->project->name}\" est attendu pour le {$report->due_date->toDateString()}.",
                "/projects/{$report->project_id}",
                ['report_id' => $report->id, 'project_id' => $report->project_id],
            );
            $notified++;
        }

        $this->info("{$notified} rappel(s) de rapport envoyé(s).");

        return self::SUCCESS;
    }
}
