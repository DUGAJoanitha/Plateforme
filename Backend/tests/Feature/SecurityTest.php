<?php

namespace Tests\Feature;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_user_cannot_access_protected_api()
    {
        $response = $this->getJson('/api/v1/auth/me');
        $response->assertStatus(401);
    }

    public function test_authenticated_user_can_access_protected_api()
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);

        Sanctum::actingAs($user, ['*']);
        $response = $this->getJson('/api/v1/auth/me');
        $response->assertStatus(200);
    }

    public function test_user_cannot_access_project_from_another_organisation()
    {
        $org1 = Organisation::factory()->create();
        $org2 = Organisation::factory()->create();

        $user = User::factory()->create(['org_id' => $org1->id, 'role' => 'coordinator']);
        $project = Project::factory()->create(['org_id' => $org2->id]);

        // Route to get project details
        Sanctum::actingAs($user, ['*']);
        $response = $this->getJson("/api/v1/projects/{$project->id}");
        
        // Assuming your Controller checks authorizeProject() which throws a 403
        $response->assertStatus(403);
    }

    public function test_super_admin_can_access_any_project()
    {
        $org1 = Organisation::factory()->create();
        $org2 = Organisation::factory()->create();

        $superAdmin = User::factory()->create(['org_id' => $org1->id, 'role' => 'super_admin']);
        $project = Project::factory()->create(['org_id' => $org2->id]);

        Sanctum::actingAs($superAdmin, ['*']);
        $response = $this->getJson("/api/v1/projects/{$project->id}");

        $response->assertStatus(200);
    }

    /**
     * Plan (finance avancée) §C / §P0 — a partner/bailleur must only reach
     * project(s) it actually funds. Same organisation is not enough: unlike
     * every other role, org-wide access does not imply project access for
     * partner. Regression guard for AuthorizesOrganisation::authorizeProject().
     */
    public function test_partner_cannot_access_a_project_in_their_own_organisation_they_do_not_fund(): void
    {
        $org = Organisation::factory()->create();
        $partner = User::factory()->create(['org_id' => $org->id, 'role' => 'partner']);
        $fundedProject = Project::factory()->create(['org_id' => $org->id]);
        $otherProject = Project::factory()->create(['org_id' => $org->id]);
        $fundedProject->members()->attach($partner->id);

        Sanctum::actingAs($partner, ['*']);

        $this->getJson("/api/v1/projects/{$fundedProject->id}/finance/summary")->assertStatus(200);
        $this->getJson("/api/v1/projects/{$otherProject->id}/finance/summary")->assertStatus(403);
    }

    /**
     * Every non-partner role stays org-wide (unchanged behaviour) — the
     * project-membership check added for partner must not leak onto them.
     */
    public function test_non_partner_roles_keep_org_wide_project_access_without_membership(): void
    {
        $org = Organisation::factory()->create();
        $project = Project::factory()->create(['org_id' => $org->id]);

        foreach (['coordinator', 'se_manager', 'accountant'] as $role) {
            $user = User::factory()->create(['org_id' => $org->id, 'role' => $role]);
            Sanctum::actingAs($user, ['*']);
            $this->getJson("/api/v1/projects/{$project->id}")->assertStatus(200);
        }
    }
}
