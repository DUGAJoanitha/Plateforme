<?php

namespace Tests\Feature\Api;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Locks in ReportPolicy — the same class of fix already applied to Finance/
 * KPI/Field/Risk: no role should reach a Reports endpoint it isn't explicitly
 * granted. Unlike those modules, partner has near-full access here (generate/
 * index/download, all types including financial/full) — a deliberate product
 * exception, wider than the Finance/KPI/Risk modules underneath. Deletion is
 * the only action restricted for partner on this module. field_agent remains
 * fully blocked, no identified business need.
 */
class ReportPermissionsTest extends TestCase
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
        // partner/bailleur is scoped to project(s) it funds (authorizeProject);
        // membership is a no-op for every other role, which stays org-scoped.
        $this->project->members()->syncWithoutDetaching([$user->id]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    private function makeReport(array $overrides = []): Report
    {
        $filePath = 'reports/test-report-' . uniqid() . '.pdf';
        Storage::disk('public')->put($filePath, 'fake pdf content');

        return Report::create(array_merge([
            'project_id' => $this->project->id,
            'title' => 'Test Report',
            'type' => 'full',
            'status' => 'generated',
            'file_path' => $filePath,
        ], $overrides));
    }

    // ── generate ─────────────────────────────────────────────────────────

    public function test_coordinator_se_manager_accountant_and_super_admin_can_generate_all_types(): void
    {
        Storage::fake('public');

        foreach (['coordinator', 'se_manager', 'accountant', 'super_admin'] as $role) {
            foreach (['summary', 'financial', 'activities', 'full'] as $type) {
                $this->loginAs($role);
                $this->postJson("/api/v1/projects/{$this->project->id}/reports/generate", ['type' => $type])
                    ->assertStatus(201);
            }
        }
    }

    public function test_field_agent_cannot_generate_report(): void
    {
        Storage::fake('public');

        $this->loginAs('field_agent');
        $this->postJson("/api/v1/projects/{$this->project->id}/reports/generate", ['type' => 'summary'])
            ->assertStatus(403);
    }

    /**
     * partner reads (index/download) but never triggers generation, no type
     * exception — 403 on every type, same as field_agent above.
     */
    public function test_partner_cannot_generate_report_of_any_type(): void
    {
        Storage::fake('public');

        foreach (['summary', 'financial', 'activities', 'full'] as $type) {
            $this->loginAs('partner');
            $this->postJson("/api/v1/projects/{$this->project->id}/reports/generate", ['type' => $type])
                ->assertStatus(403);
        }
    }

    // ── index ────────────────────────────────────────────────────────────

    public function test_coordinator_se_manager_accountant_super_admin_and_partner_can_list_reports(): void
    {
        Storage::fake('public');
        $this->makeReport();

        foreach (['coordinator', 'se_manager', 'accountant', 'super_admin', 'partner'] as $role) {
            $this->loginAs($role);
            $this->getJson("/api/v1/projects/{$this->project->id}/reports")->assertStatus(200);
        }
    }

    public function test_field_agent_cannot_list_reports(): void
    {
        $this->loginAs('field_agent');
        $this->getJson("/api/v1/projects/{$this->project->id}/reports")->assertStatus(403);
    }

    // ── download ─────────────────────────────────────────────────────────

    public function test_coordinator_se_manager_accountant_super_admin_and_partner_can_download_report(): void
    {
        Storage::fake('public');

        foreach (['coordinator', 'se_manager', 'accountant', 'super_admin', 'partner'] as $role) {
            $report = $this->makeReport();
            $this->loginAs($role);
            $this->get("/api/v1/reports/{$report->id}/download")->assertStatus(200);
        }
    }

    public function test_field_agent_cannot_download_report(): void
    {
        Storage::fake('public');
        $report = $this->makeReport();

        $this->loginAs('field_agent');
        $this->get("/api/v1/reports/{$report->id}/download")->assertStatus(403);
    }

    // ── destroy ──────────────────────────────────────────────────────────

    public function test_coordinator_se_manager_accountant_and_super_admin_can_delete_report(): void
    {
        Storage::fake('public');

        foreach (['coordinator', 'se_manager', 'accountant', 'super_admin'] as $role) {
            $report = $this->makeReport();
            $this->loginAs($role);
            $this->deleteJson("/api/v1/reports/{$report->id}")->assertStatus(200);
        }
    }

    /**
     * The only restriction for partner on this module: generate/index/
     * download stay open (see above), but deletion is forbidden.
     */
    public function test_partner_cannot_delete_report(): void
    {
        Storage::fake('public');
        $report = $this->makeReport();

        $this->loginAs('partner');
        $this->deleteJson("/api/v1/reports/{$report->id}")->assertStatus(403);
    }

    public function test_field_agent_cannot_delete_report(): void
    {
        Storage::fake('public');
        $report = $this->makeReport();

        $this->loginAs('field_agent');
        $this->deleteJson("/api/v1/reports/{$report->id}")->assertStatus(403);
    }
}
