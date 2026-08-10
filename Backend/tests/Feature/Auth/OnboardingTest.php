<?php

namespace Tests\Feature\Auth;

use App\Models\Organisation;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OnboardingTest extends TestCase
{
    public function test_super_admin_login_is_gated_when_org_not_onboarded(): void
    {
        $org = Organisation::factory()->create(['onboarding_completed_at' => null]);
        $admin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'password',
        ]);

        $response->assertStatus(202)
            ->assertJson(['requires_onboarding' => true])
            ->assertJsonStructure(['access_token', 'user']);
    }

    public function test_non_super_admin_login_is_not_gated_by_onboarding(): void
    {
        $org = Organisation::factory()->create(['onboarding_completed_at' => null]);
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);

        $this->postJson('/api/v1/auth/login', [
            'email' => $coordinator->email,
            'password' => 'password',
        ])->assertStatus(200)->assertJsonStructure(['access_token']);
    }

    public function test_scoped_onboarding_token_cannot_reach_other_protected_routes(): void
    {
        $org = Organisation::factory()->create(['onboarding_completed_at' => null]);
        $admin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'password',
        ]);
        $token = $login->json('access_token');

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/dashboard')
            ->assertStatus(403);
    }

    public function test_scoped_token_can_reach_onboarding_status_and_complete(): void
    {
        $org = Organisation::factory()->create(['onboarding_completed_at' => null]);
        $admin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'password',
        ]);
        $token = $login->json('access_token');

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/onboarding/status')
            ->assertStatus(200)
            ->assertJsonPath('data.pending', true)
            ->assertJsonCount(6, 'data.sectors');

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/api/v1/onboarding/complete', [
                'sector' => 'ngo',
                'project_description' => "Programme d'autonomisation des femmes rurales",
            ])
            ->assertStatus(200)
            ->assertJsonStructure(['access_token', 'redirect_to', 'user']);
    }

    public function test_complete_rejects_invalid_sector(): void
    {
        $org = Organisation::factory()->create(['onboarding_completed_at' => null]);
        $admin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);
        Sanctum::actingAs($admin, ['onboarding_only']);

        $this->postJson('/api/v1/onboarding/complete', [
            'sector' => 'not-a-real-sector',
        ])->assertStatus(422)->assertJsonValidationErrors('sector');
    }

    public function test_complete_marks_org_onboarded_and_stores_presets(): void
    {
        $org = Organisation::factory()->create(['onboarding_completed_at' => null]);
        $admin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'password',
        ]);
        $token = $login->json('access_token');

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/api/v1/onboarding/complete', [
                'sector' => 'donor',
            ])->assertStatus(200);

        $org->refresh();
        $this->assertNotNull($org->onboarding_completed_at);
        $this->assertEquals('donor', $org->sector);
        $this->assertEquals('Projets financés', $org->settings_json['vocabulary']['beneficiary_label']);
        $this->assertNotEmpty($org->settings_json['suggested_kpi_templates']);

        $this->assertDatabaseHas('audit_logs', [
            'model_id' => $org->id,
            'action' => 'onboarding_completed',
        ]);
    }

    public function test_after_completion_login_no_longer_gated(): void
    {
        $org = Organisation::factory()->create(['onboarding_completed_at' => null]);
        $admin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);
        Sanctum::actingAs($admin, ['onboarding_only']);

        $this->postJson('/api/v1/onboarding/complete', ['sector' => 'research'])
            ->assertStatus(200);

        $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertStatus(200)->assertJsonStructure(['access_token']);
    }
}
