<?php

namespace Tests\Feature\Auth;

use App\Models\Organisation;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MustChangePasswordTest extends TestCase
{
    public function test_admin_created_user_has_must_change_password(): void
    {
        $org = Organisation::factory()->create();
        $admin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/v1/users', [
            'name' => 'Nouvel Agent',
            'email' => 'nouvel.agent@example.com',
            'role' => 'field_agent',
            'org_id' => $org->id,
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', [
            'email' => 'nouvel.agent@example.com',
            'must_change_password' => true,
        ]);
    }

    public function test_login_with_must_change_password_returns_scoped_token(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create([
            'org_id' => $org->id,
            'must_change_password' => true,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertStatus(202)
            ->assertJson(['must_change_password' => true])
            ->assertJsonStructure(['access_token', 'user']);
    }

    public function test_scoped_token_cannot_reach_other_protected_routes(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create([
            'org_id' => $org->id,
            'must_change_password' => true,
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);
        $token = $login->json('access_token');

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/dashboard')
            ->assertStatus(403);
    }

    public function test_scoped_token_can_reach_change_password(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create([
            'org_id' => $org->id,
            'must_change_password' => true,
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);
        $token = $login->json('access_token');

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'password',
                'password' => 'NewSecure123!',
                'password_confirmation' => 'NewSecure123!',
            ])
            ->assertStatus(200)
            ->assertJsonStructure(['access_token', 'redirect_to', 'user']);
    }

    public function test_change_password_rejects_wrong_current_password(): void
    {
        $user = User::factory()->create(['must_change_password' => true]);
        Sanctum::actingAs($user, ['password_change_only']);

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'wrong-password',
            'password' => 'NewSecure123!',
            'password_confirmation' => 'NewSecure123!',
        ])->assertStatus(422)->assertJsonValidationErrors('current_password');
    }

    public function test_change_password_rejects_weak_password(): void
    {
        $user = User::factory()->create(['must_change_password' => true]);
        Sanctum::actingAs($user, ['password_change_only']);

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'password',
            'password' => 'weakpass',
            'password_confirmation' => 'weakpass',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_change_password_rejects_same_password(): void
    {
        $user = User::factory()->create(['must_change_password' => true]);
        Sanctum::actingAs($user, ['password_change_only']);

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'password',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_change_password_clears_flag_issues_full_token_and_logs_audit(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create([
            'org_id' => $org->id,
            'must_change_password' => true,
        ]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);
        $token = $login->json('access_token');

        $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/api/v1/auth/change-password', [
                'current_password' => 'password',
                'password' => 'NewSecure123!',
                'password_confirmation' => 'NewSecure123!',
            ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'must_change_password' => false,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'password_changed',
        ]);

        // The freshly issued token should carry full '*' abilities — checked
        // directly against the DB rather than via a second live request with
        // a different bearer token in the same test method, which trips a
        // known Laravel test-guard caching quirk (see AuthenticationTest /
        // earlier project notes: chaining two different tokens in one method
        // behaves unpredictably even though each token works fine in isolation).
        $newToken = $response->json('access_token');
        $tokenId = (int) explode('|', $newToken)[0];
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $tokenId,
            'tokenable_id' => $user->id,
        ]);
        $storedAbilities = \Laravel\Sanctum\PersonalAccessToken::find($tokenId)?->abilities;
        $this->assertEquals(['*'], $storedAbilities);
    }

    /**
     * Regression test: the previous regex's character class
     * ([A-Za-z\d@$!%*?&]) silently rejected any password using a special
     * character outside that closed list — '#' being the reported case —
     * even though it otherwise met every strength requirement. Replaced with
     * Laravel's native Password::min()->mixedCase()->numbers()->symbols(),
     * which accepts any standard symbol.
     */
    public function test_change_password_accepts_a_password_containing_hash(): void
    {
        $user = User::factory()->create(['must_change_password' => true]);
        Sanctum::actingAs($user, ['password_change_only']);

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'password',
            'password' => 'Amenuveve@#2007',
            'password_confirmation' => 'Amenuveve@#2007',
        ])->assertStatus(200);
    }

    public function test_normal_login_unaffected_when_flag_is_false(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create([
            'org_id' => $org->id,
            'must_change_password' => false,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertStatus(200)->assertJsonStructure(['access_token']);
    }
}
