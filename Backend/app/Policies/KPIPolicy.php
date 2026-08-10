<?php

namespace App\Policies;

use App\Models\KPI;
use App\Models\User;

/**
 * Role capability for KPIs. Multi-tenant boundary (org scoping) is enforced
 * separately by AuthorizesOrganisation::authorizeProject() in the controller.
 *
 * Replaces the dead 'manage_kpis'/'collect_kpis' strings that used to sit in
 * User::can()'s role-permission map without ever being checked anywhere.
 */
class KPIPolicy
{
    private const FULL_ACCESS_ROLES = ['coordinator', 'se_manager', 'super_admin'];

    /**
     * List endpoint (index): field_agent is let through here, but the
     * controller must additionally filter the query to their linked KPIs
     * only — this ability just decides who may call the endpoint at all.
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true) || $user->role === 'field_agent';
    }

    /**
     * Single-KPI read (history/performance/show). field_agent only sees a KPI
     * that is linked, via a FieldForm, to a submission tied to one of their
     * assigned activities (see KPI::isAccessibleToFieldAgent()).
     */
    public function view(User $user, KPI $kpi): bool
    {
        if (in_array($user->role, self::FULL_ACCESS_ROLES, true)) {
            return true;
        }

        if ($user->role === 'field_agent') {
            return $kpi->isAccessibleToFieldAgent($user);
        }

        return false;
    }

    /**
     * Manual creation is the normal flow — a Goal no longer auto-generates a
     * tracking KPI (it produced permanently-unused "0%" KPIs whenever nobody
     * recorded a measurement). Same roles as update()/addMeasure().
     */
    public function create(User $user): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function update(User $user, KPI $kpi): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    /**
     * Manual measurement entry. field_agent is NEVER allowed here, even for a
     * KPI they can otherwise read — their only path to affecting a KPI's
     * value is the automatic field-collection pipeline (see
     * FieldController::validateSubmission), not a direct call to this endpoint.
     */
    public function addMeasure(User $user, KPI $kpi): bool
    {
        return in_array($user->role, self::FULL_ACCESS_ROLES, true);
    }

    public function delete(User $user, KPI $kpi): bool
    {
        return in_array($user->role, ['coordinator', 'super_admin'], true);
    }
}
