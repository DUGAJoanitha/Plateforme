<?php

namespace App\Policies;

use App\Models\Organisation;
use App\Models\User;

/**
 * Tenant management is super_admin-only: an organisation is the tenant boundary
 * itself, so no other role may create, edit or list organisations other than its own.
 */
class OrganisationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'super_admin';
    }

    public function view(User $user, Organisation $organisation): bool
    {
        return $user->role === 'super_admin' || $user->org_id === $organisation->id;
    }

    public function create(User $user): bool
    {
        return $user->role === 'super_admin';
    }

    public function update(User $user, Organisation $organisation): bool
    {
        return $user->role === 'super_admin';
    }

    public function delete(User $user, Organisation $organisation): bool
    {
        return $user->role === 'super_admin';
    }
}
