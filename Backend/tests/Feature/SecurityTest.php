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

    /**
     * GET /projects (used by every project-selector dropdown: Reports,
     * Finance, KPIs, Risques, Terrain...) used to return every project in
     * the org regardless of role, while authorizeProject() already rejected
     * a partner opening one they don't fund — a partner could pick an
     * unfunded project from the list and only find out it was never
     * reachable after a confusing 403. The list must agree with what's
     * actually reachable.
     */
    public function test_project_list_only_returns_funded_projects_for_partner(): void
    {
        $org = Organisation::factory()->create();
        $partner = User::factory()->create(['org_id' => $org->id, 'role' => 'partner']);
        $fundedProject = Project::factory()->create(['org_id' => $org->id]);
        $otherProject = Project::factory()->create(['org_id' => $org->id]);
        $fundedProject->members()->attach($partner->id);

        Sanctum::actingAs($partner, ['*']);
        $ids = collect($this->getJson('/api/v1/projects')->assertStatus(200)->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($fundedProject->id));
        $this->assertFalse($ids->contains($otherProject->id));
    }

    /**
     * ProjectPolicy::create() — project creation is a planning decision, not
     * an oversight one. Previously unguarded entirely: store() called no
     * policy at all, so any authenticated org member could create a project
     * via the API regardless of what the UI showed.
     */
    public function test_only_certain_roles_can_create_a_project(): void
    {
        $org = Organisation::factory()->create();
        $payload = [
            'name' => 'Nouveau projet',
            'budget_total' => 1000,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ];

        foreach (['super_admin', 'se_manager', 'accountant', 'partner'] as $role) {
            $user = User::factory()->create(['org_id' => $org->id, 'role' => $role]);
            Sanctum::actingAs($user, ['*']);
            $this->postJson('/api/v1/projects', $payload)->assertStatus(403);
        }

        foreach (['coordinator', 'field_agent'] as $role) {
            $user = User::factory()->create(['org_id' => $org->id, 'role' => $role]);
            Sanctum::actingAs($user, ['*']);
            $this->postJson('/api/v1/projects', $payload)->assertStatus(201);
        }
    }
}
