<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\FieldSubmission;
use App\Models\FraudCheckResult;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "KPI Qualité des Données et de la Plateforme" (catégorie 4) : taux
 * d'anomalies détectées par l'IA, délai de génération de rapports, taux
 * d'utilisation de la plateforme. Taux de collecte terrain et disponibilité
 * de la plateforme sont hors scope (pas de notion de "formulaires attendus"
 * ni de monitoring d'infrastructure dans le code — décision explicite).
 */
class PlatformQualityKpisTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;
    private User $admin;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organisation::factory()->create();
        $this->project = Project::factory()->create(['org_id' => $this->org->id]);
        $this->admin = User::factory()->create(['org_id' => $this->org->id, 'role' => 'super_admin']);
    }

    public function test_anomaly_rate_counts_only_checked_submissions(): void
    {
        // Flagged.
        $flagged = FieldSubmission::factory()->create();
        FraudCheckResult::create(['field_submission_id' => $flagged->id, 'check_type' => 'gps_bounds', 'result' => 'flagged']);

        // Checked, clean.
        $clean = FieldSubmission::factory()->create();
        FraudCheckResult::create(['field_submission_id' => $clean->id, 'check_type' => 'gps_bounds', 'result' => 'passed']);

        // Never checked — must not dilute the denominator.
        FieldSubmission::factory()->create();

        Sanctum::actingAs($this->admin, ['*']);
        $data = $this->getJson('/api/v1/admin/dashboard')->assertStatus(200)->json('data.data_quality');

        $this->assertSame(2, $data['submissions_checked']);
        $this->assertSame(1, $data['submissions_flagged']);
        $this->assertEquals(50.0, $data['anomaly_rate']);
    }

    public function test_anomaly_rate_is_zero_when_nothing_checked_yet(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $data = $this->getJson('/api/v1/admin/dashboard')->assertStatus(200)->json('data.data_quality');

        $this->assertSame(0, $data['submissions_checked']);
        $this->assertEquals(0, $data['anomaly_rate']);
    }

    public function test_multiple_flags_on_the_same_submission_count_once(): void
    {
        $flagged = FieldSubmission::factory()->create();
        FraudCheckResult::create(['field_submission_id' => $flagged->id, 'check_type' => 'gps_bounds', 'result' => 'flagged']);
        FraudCheckResult::create(['field_submission_id' => $flagged->id, 'check_type' => 'photo_duplicate', 'result' => 'flagged']);

        Sanctum::actingAs($this->admin, ['*']);
        $data = $this->getJson('/api/v1/admin/dashboard')->assertStatus(200)->json('data.data_quality');

        $this->assertSame(1, $data['submissions_checked']);
        $this->assertSame(1, $data['submissions_flagged']);
    }

    public function test_report_generation_stats_reflect_delay_and_failure_rate(): void
    {
        $fast = Report::create(['project_id' => $this->project->id, 'title' => 'R1', 'type' => 'summary', 'status' => 'generated']);
        \DB::table('reports')->where('id', $fast->id)->update(['updated_at' => now()->addSeconds(2)]);

        $slow = Report::create(['project_id' => $this->project->id, 'title' => 'R2', 'type' => 'financial', 'status' => 'generated']);
        \DB::table('reports')->where('id', $slow->id)->update(['updated_at' => now()->addSeconds(8)]);

        Report::create(['project_id' => $this->project->id, 'title' => 'R3', 'type' => 'activities', 'status' => 'failed']);

        Sanctum::actingAs($this->admin, ['*']);
        $data = $this->getJson('/api/v1/admin/dashboard')->assertStatus(200)->json('data.report_generation');

        $this->assertSame(2, $data['total_generated']);
        $this->assertEquals(5.0, $data['avg_generation_seconds']);
        // 1 failed out of 3 attempted (2 generated + 1 failed).
        $this->assertEquals(33.3, $data['failure_rate']);
    }

    public function test_platform_usage_stats_track_active_users_and_logins_by_role(): void
    {
        $this->admin->update(['last_login_at' => now()]);
        $coordinator = User::factory()->create(['org_id' => $this->org->id, 'role' => 'coordinator', 'last_login_at' => now()->subDays(2)]);
        $stale = User::factory()->create(['org_id' => $this->org->id, 'role' => 'se_manager', 'last_login_at' => now()->subDays(45)]);

        AuditLog::create(['user_id' => $coordinator->id, 'action' => 'login', 'model_type' => User::class, 'model_id' => $coordinator->id]);
        AuditLog::create(['user_id' => $coordinator->id, 'action' => 'login', 'model_type' => User::class, 'model_id' => $coordinator->id]);
        AuditLog::create(['user_id' => $this->admin->id, 'action' => 'login', 'model_type' => User::class, 'model_id' => $this->admin->id]);
        // Yesterday's login must not count in "today" — 'created_at' isn't
        // fillable on AuditLog, so it must be backdated via a raw update
        // (create() would silently ignore it and default to now()).
        $staleLogin = AuditLog::create(['user_id' => $stale->id, 'action' => 'login', 'model_type' => User::class, 'model_id' => $stale->id]);
        \DB::table('audit_logs')->where('id', $staleLogin->id)->update(['created_at' => now()->subDay()]);

        Sanctum::actingAs($this->admin, ['*']);
        $data = $this->getJson('/api/v1/admin/dashboard')->assertStatus(200)->json('data.usage_stats');

        $this->assertSame(2, $data['active_users_7d']); // admin (now) + coordinator (2d)
        $this->assertSame(2, $data['active_users_30d']); // same 2 — the stale user at 45d falls outside the 30d window too
        $this->assertSame(2, $data['logins_today_by_role']['coordinator']);
        $this->assertSame(1, $data['logins_today_by_role']['super_admin']);
        $this->assertArrayNotHasKey('se_manager', $data['logins_today_by_role']);
    }
}
