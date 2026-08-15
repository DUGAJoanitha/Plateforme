<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

/**
 * Role capability for projects. Multi-tenant boundary (org scoping) is
 * enforced separately by AuthorizesOrganisation::authorizeProject() in the
 * controller — this policy only decides which roles may act at all.
 * index()/show() are intentionally untouched (already org-scoped, readable
 * by every role with access to the project) — the accountant in particular
 * still needs to list/read projects to pick which one's budget to manage
 * from the Finance module, even though the Projects module itself is
 * hidden from their sidebar.
 */
class ProjectPolicy
{
    /**
     * Project creation is a planning decision, not an oversight one —
     * restricted to the roles that actually run the project day to day.
     * super_admin, se_manager, accountant and partner keep every OTHER
     * capability they already had (viewing, editing where update() already
     * allows it, managing finance, etc.) — only initiating a brand new
     * project is off the table for them. Previously unguarded entirely:
     * store() called no policy at all, so any authenticated org member
     * could create a project via the API regardless of what the UI showed.
     */
    public function create(User $user): bool
    {
        return ! in_array($user->role, ['super_admin', 'se_manager', 'accountant', 'partner'], true);
    }

    public function update(User $user, Project $project): bool
    {
        return in_array($user->role, ['coordinator', 'se_manager', 'super_admin'], true);
    }

    /**
     * Deleting a project is heavier-consequence than editing it — se_manager
     * can update but not delete, unlike update()'s three allowed roles.
     */
    public function delete(User $user, Project $project): bool
    {
        return in_array($user->role, ['coordinator', 'super_admin'], true);
    }

    /**
     * Plan §2.1 — restauration d'un projet archivé. Volontairement la plus
     * restrictive des policies projet : seule la restauration d'un projet
     * (avec tout son historique) mérite le super_admin uniquement — elle
     * n'affecte aucune capacité existante des autres rôles.
     */
    public function restore(User $user, Project $project): bool
    {
        return $user->role === 'super_admin';
    }
}
