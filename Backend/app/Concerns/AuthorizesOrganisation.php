<?php

namespace App\Concerns;

use App\Models\Project;

/**
 * Central multi-tenant guard: a project (and anything scoped to it) is only
 * reachable by users in the same organisation, except super_admin who sees everything.
 * Was previously duplicated verbatim across Project/Activity/KPI/Finance/Field/AI/Report controllers.
 */
trait AuthorizesOrganisation
{
    protected function authorizeProject(Project $project): void
    {
        if ($project->org_id !== auth()->user()->org_id && auth()->user()->role !== 'super_admin') {
            abort(403, 'Unauthorized access to this project');
        }

        // Plan (finance avancée) §C — organisation-level isolation is not
        // enough for partner/bailleur accounts: a funder must only reach the
        // project(s) they actually fund, never every project in the org.
        // Every other role keeps exactly its prior (org-wide) access.
        if (auth()->user()->role === 'partner' && ! $project->members()->where('users.id', auth()->id())->exists()) {
            abort(403, 'Unauthorized access to this project');
        }
    }
}
