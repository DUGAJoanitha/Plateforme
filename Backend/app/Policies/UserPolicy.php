<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    /**
     * Only roles that coordinate people/teams need to browse the user directory.
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'coordinator', 'se_manager'], true);
    }

    public function view(User $user, User $target): bool
    {
        return $user->role === 'super_admin' || $user->org_id === $target->org_id;
    }

    public function create(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'coordinator'], true);
    }

    /**
     * Self-service profile edit (Settings > Profil/Sécurité/Notifications)
     * is open to every role — UserController::update() is the one that
     * restricts a self-edit down to the safe fields (name/phone/bio/avatar/
     * email/notification_preferences), never role/is_active, unless the
     * actor also has admin authority below.
     */
    public function update(User $user, User $target): bool
    {
        if ($user->id === $target->id) {
            return true;
        }

        if ($user->role === 'super_admin') {
            return true;
        }

        return $user->role === 'coordinator' && $user->org_id === $target->org_id;
    }

    public function delete(User $user, User $target): bool
    {
        if ($user->id === $target->id) {
            return false; // can't remove your own account through this endpoint
        }

        if ($user->role === 'super_admin') {
            return true;
        }

        return $user->role === 'coordinator' && $user->org_id === $target->org_id;
    }
}
