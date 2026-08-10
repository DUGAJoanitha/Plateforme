<?php

namespace App\Services;

use App\Events\NotificationCreated;
use App\Models\Notification;
use App\Models\Project;
use App\Models\User;

/**
 * Central place to raise in-app notifications for a project's oversight roles
 * (there is no ProjectTeamMember table yet, so "the project team" is approximated
 * as coordinator/se_manager users within the project's organisation).
 *
 * Every notification funnels through notifyUser(), which is also the single
 * point where the real-time broadcast (NotificationCreated, private channel
 * user.{id} — see routes/channels.php) is fired. There are no dedicated
 * per-type Notification classes (BudgetAlertNotification etc.) in this
 * codebase to add ShouldBroadcast to individually — this service IS that
 * integration point.
 */
class NotificationService
{
    /**
     * @param  array<int, string>  $roles
     * @param  array<string, mixed>  $data
     */
    public function notifyOrgRoles(Project $project, array $roles, string $type, string $title, string $body, ?string $link = null, array $data = []): void
    {
        $users = User::where('org_id', $project->org_id)
            ->whereIn('role', $roles)
            ->where('is_active', true)
            ->get();

        foreach ($users as $user) {
            $this->notifyUser($user, $type, $title, $body, $link, $data);
        }
    }

    /**
     * Notify a single user — backs the Inbox tabs (assigned/mentioned/shared/
     * overdue/reminder) added for the "Boîte de réception" module. `$link` is
     * the frontend route the Inbox item navigates to when clicked.
     */
    public function notifyUser(User $user, string $type, string $title, string $body, ?string $link = null, array $data = []): void
    {
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'link' => $link,
            'data_json' => $data,
        ]);

        // The live push is best-effort: a broadcast-server hiccup (Reverb not
        // running, misconfigured host, etc.) must never fail the underlying
        // action that triggered the notification (e.g. submitting an expense).
        // The database row above is already the source of truth for history.
        try {
            broadcast(new NotificationCreated($notification));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
