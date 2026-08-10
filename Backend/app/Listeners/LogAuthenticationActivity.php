<?php

namespace App\Listeners;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;

/**
 * Populates the previously-unused audit_logs table with a connection history:
 * successful logins, logouts, and failed attempts (when the email matched a real user).
 */
class LogAuthenticationActivity
{
    public function handleLogin(Login $event): void
    {
        $this->log($event->user, 'login');
    }

    public function handleLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            $this->log($event->user, 'logout');
        }
    }

    public function handleFailed(Failed $event): void
    {
        if ($event->user instanceof User) {
            $this->log($event->user, 'login_failed');
        }
    }

    private function log(User $user, string $action): void
    {
        AuditLog::create([
            'user_id' => $user->id,
            'action' => $action,
            'model_type' => User::class,
            'model_id' => $user->id,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
