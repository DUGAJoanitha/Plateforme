<?php

namespace App\Policies;

use App\Models\Report;
use App\Models\User;

/**
 * Role capability for the Reports module (PDF/Excel generation, listing,
 * download, deletion). Multi-tenant boundary (org scoping) is enforced
 * separately by AuthorizesOrganisation::authorizeProject() in the controller.
 *
 * partner (Bailleur/Partenaire): may list and download reports of every type,
 * including financial/full (raw budget line detail) — a deliberate product
 * exception, wider than the Finance/KPI/Risk modules underneath. But partner
 * may NOT trigger generation (no type exception) and may NOT delete — the
 * only actions this role performs are read-only (index/download).
 *
 * field_agent: fully blocked, no identified business need on this module.
 */
class ReportPolicy
{
    private const CAN_LIST_DOWNLOAD = ['coordinator', 'se_manager', 'accountant', 'super_admin', 'partner'];

    private const CAN_GENERATE = ['coordinator', 'se_manager', 'accountant', 'super_admin'];

    private const CAN_DELETE = ['coordinator', 'se_manager', 'accountant', 'super_admin'];

    public function viewAny(User $user): bool
    {
        return in_array($user->role, self::CAN_LIST_DOWNLOAD, true);
    }

    public function view(User $user, Report $report): bool
    {
        return in_array($user->role, self::CAN_LIST_DOWNLOAD, true);
    }

    public function generate(User $user): bool
    {
        return in_array($user->role, self::CAN_GENERATE, true);
    }

    public function delete(User $user, Report $report): bool
    {
        return in_array($user->role, self::CAN_DELETE, true);
    }
}
