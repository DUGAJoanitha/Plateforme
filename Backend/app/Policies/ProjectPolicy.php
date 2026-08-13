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
