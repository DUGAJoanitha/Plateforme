<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_creates_an_audit_log_entry(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertStatus(200);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'login',
        ]);
    }

    public function test_failed_login_creates_an_audit_log_entry(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertStatus(401);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'login_failed',
        ]);
    }

    public function test_logout_creates_an_audit_log_entry(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/auth/logout')->assertStatus(200);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'logout',
        ]);
    }

    public function test_user_can_view_own_audit_logs(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        Sanctum::actingAs($user, ['*']);
        $this->getJson('/api/v1/auth/audit-logs')
            ->assertStatus(200)
            ->assertJsonStructure(['data', 'meta']);
    }

    public function test_super_admin_can_view_organisation_audit_logs(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);
        $otherUser = User::factory()->create(['org_id' => $org->id]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $otherUser->email,
            'password' => 'password',
        ]);

        Sanctum::actingAs($superAdmin, ['*']);
        $this->getJson("/api/v1/organisations/{$org->id}/audit-logs")
            ->assertStatus(200)
            ->assertJsonStructure(['data', 'meta']);
    }

    public function test_non_super_admin_cannot_view_other_org_audit_logs(): void
    {
        $org = Organisation::factory()->create();
        $otherOrg = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);

        Sanctum::actingAs($coordinator, ['*']);

        $this->getJson("/api/v1/organisations/{$otherOrg->id}/audit-logs")->assertStatus(403);
    }

    // ── Settings Priority 8: filtering ──────────────────────────────────────

    public function test_own_audit_logs_can_be_filtered_by_action(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);
        AuditLog::create(['user_id' => $user->id, 'action' => 'login', 'model_type' => User::class, 'model_id' => $user->id]);
        AuditLog::create(['user_id' => $user->id, 'action' => 'logout', 'model_type' => User::class, 'model_id' => $user->id]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson('/api/v1/auth/audit-logs?action=logout');

        $response->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame('logout', $response->json('data.0.action'));
    }

    public function test_own_audit_logs_can_be_filtered_by_date_range(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);
        $old = AuditLog::create(['user_id' => $user->id, 'action' => 'login', 'model_type' => User::class, 'model_id' => $user->id]);
        $old->forceFill(['created_at' => now()->subDays(10)])->save();
        $recent = AuditLog::create(['user_id' => $user->id, 'action' => 'login', 'model_type' => User::class, 'model_id' => $user->id]);
        $recent->forceFill(['created_at' => now()->subDay()])->save();

        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson('/api/v1/auth/audit-logs?from=' . now()->subDays(3)->toDateString());

        $response->assertStatus(200)->assertJsonCount(1, 'data');
    }

    public function test_organisation_audit_logs_can_be_filtered_by_action_and_user(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);
        $memberA = User::factory()->create(['org_id' => $org->id]);
        $memberB = User::factory()->create(['org_id' => $org->id]);
        AuditLog::create(['user_id' => $memberA->id, 'action' => 'login', 'model_type' => User::class, 'model_id' => $memberA->id]);
        AuditLog::create(['user_id' => $memberB->id, 'action' => 'login', 'model_type' => User::class, 'model_id' => $memberB->id]);
        AuditLog::create(['user_id' => $memberA->id, 'action' => 'logout', 'model_type' => User::class, 'model_id' => $memberA->id]);

        Sanctum::actingAs($superAdmin, ['*']);

        $response = $this->getJson("/api/v1/organisations/{$org->id}/audit-logs?user_id={$memberA->id}&action=login");

        $response->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertSame($memberA->id, $response->json('data.0.user_id'));
    }
}
