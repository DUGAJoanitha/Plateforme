<?php

namespace Tests\Feature\Api;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Locks in ProjectPolicy — the same class of fix already applied to
 * Finance/KPI/Risk/Field/Report: no role should reach a Project mutation
 * endpoint it isn't explicitly granted. Before this policy existed, any org
 * member (including field_agent) could update/delete a project through a
 * direct API call — only org-scoping (authorizeProject) protected it.
 * update(): coordinator/se_manager/super_admin. delete(): coordinator/
 * super_admin only — se_manager can edit but not delete, since deleting a
 * project is heavier-consequence than editing it.
 */
class ProjectPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['org_id' => $this->org->id, 'role' => $role]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    // ── update ───────────────────────────────────────────────────────────

    public function test_coordinator_se_manager_and_super_admin_can_update_project(): void
    {
        foreach (['coordinator', 'se_manager', 'super_admin'] as $role) {
            $this->loginAs($role);
            $this->putJson("/api/v1/projects/{$this->project->id}", ['name' => "Updated by {$role}"])
                ->assertStatus(200);
        }
    }

    public function test_field_agent_cannot_update_project(): void
    {
        $this->loginAs('field_agent');
        $this->putJson("/api/v1/projects/{$this->project->id}", ['name' => 'Hacked'])
            ->assertStatus(403);
    }

    public function test_accountant_cannot_update_project(): void
    {
        $this->loginAs('accountant');
        $this->putJson("/api/v1/projects/{$this->project->id}", ['name' => 'Hacked'])
            ->assertStatus(403);
    }

    public function test_partner_cannot_update_project(): void
    {
        $this->loginAs('partner');
        $this->putJson("/api/v1/projects/{$this->project->id}", ['name' => 'Hacked'])
            ->assertStatus(403);
    }

    // ── delete ───────────────────────────────────────────────────────────

    public function test_coordinator_and_super_admin_can_delete_project(): void
    {
        foreach (['coordinator', 'super_admin'] as $role) {
            $project = Project::factory()->create(['org_id' => $this->org->id]);
            $this->loginAs($role);
            $this->deleteJson("/api/v1/projects/{$project->id}")->assertStatus(200);
        }
    }

    /**
     * se_manager may update a project but not delete it — deleting is
     * heavier-consequence, reserved for coordinator/super_admin only.
     */
    public function test_se_manager_cannot_delete_project(): void
    {
        $this->loginAs('se_manager');
        $this->deleteJson("/api/v1/projects/{$this->project->id}")->assertStatus(403);
    }

    public function test_field_agent_cannot_delete_project(): void
    {
        $this->loginAs('field_agent');
        $this->deleteJson("/api/v1/projects/{$this->project->id}")->assertStatus(403);
    }

    public function test_accountant_cannot_delete_project(): void
    {
        $this->loginAs('accountant');
        $this->deleteJson("/api/v1/projects/{$this->project->id}")->assertStatus(403);
    }

    public function test_partner_cannot_delete_project(): void
    {
        $this->loginAs('partner');
        $this->deleteJson("/api/v1/projects/{$this->project->id}")->assertStatus(403);
    }

    // ── index/show unaffected for every role except accountant ─────────

    public function test_field_agent_can_still_read_projects_in_own_org(): void
    {
        $this->loginAs('field_agent');
        $this->getJson('/api/v1/projects')->assertStatus(200);
        $this->getJson("/api/v1/projects/{$this->project->id}")->assertStatus(200);
    }

    /**
     * The accountant's Projects module is hidden from the sidebar, but the
     * API itself stays open — Finance depends on GET /projects to populate
     * the project picker used to select which project's budget to manage.
     */
    public function test_accountant_can_still_read_projects_for_the_finance_picker(): void
    {
        $this->loginAs('accountant');
        $this->getJson('/api/v1/projects')->assertStatus(200);
        $this->getJson("/api/v1/projects/{$this->project->id}")->assertStatus(200);
    }

    public function test_cannot_update_project_from_another_organisation(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherProject = Project::factory()->create(['org_id' => $otherOrg->id]);

        $this->loginAs('coordinator');
        $this->putJson("/api/v1/projects/{$otherProject->id}", ['name' => 'Intrusion'])
            ->assertStatus(403);
    }
}
