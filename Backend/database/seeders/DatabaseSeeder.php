<?php

namespace Database\Seeders;

use App\Models\Organisation;
use App\Models\User;
use App\Models\ValidationRule;
use Illuminate\Database\Seeder;

/**
 * Demo data for a mono-organisation deployment (this app is single-tenant,
 * not a multi-org SaaS — see the onboarding flow, which sets up exactly one
 * organisation for the initial super_admin account): one organisation, one
 * user per role, all with a known password, so login can be exercised end
 * to end on every platform (web, mobile) without guessing credentials.
 *
 * Shared password for every seeded account: Password123!
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Pre-onboarded so the seeded super_admin isn't gated to /onboarding
        // on first login (see AuthController::login).
        $nexova = Organisation::create([
            'name' => 'ONG Nexova Togo',
            'type' => 'NGO',
            'sector' => 'ngo',
            'country' => 'Togo',
            'settings_json' => ['theme' => 'light'],
            'onboarding_completed_at' => now(),
        ]);

        // Informational expense-validation threshold (see Organisation::getExpenseValidationThreshold()) —
        // 500 000 matches the historical hardcoded default so seeded demo expenses keep behaving the same.
        ValidationRule::create(['organisation_id' => $nexova->id, 'threshold_amount' => 500000, 'active' => true]);

        $password = 'Password123!';

        $roles = [
            'super_admin' => 'Admin Système',
            'coordinator' => 'Coordinateur Projet',
            'se_manager' => 'Responsable Suivi-Évaluation',
            'field_agent' => 'Agent Terrain',
            'accountant' => 'Comptable',
            // 'funder' merged into 'partner' — see 2026_07_27_014516_merge_funder_role_into_partner.php.
            'partner' => 'Bailleur/Partenaire',
        ];

        foreach ($roles as $role => $name) {
            User::create([
                'name' => $name,
                'email' => "{$role}@nexova.test",
                'password' => $password,
                'org_id' => $nexova->id,
                'role' => $role,
                'is_active' => true,
                // Demo accounts are pre-vetted for immediate login, unlike a
                // real admin-created account (see UserController::store).
                'must_change_password' => false,
            ]);
        }
    }
}
