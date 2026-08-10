<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Models\Organisation;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    /**
     * Test user can register
     */
    public function test_user_can_register(): void
    {
        $organisation = Organisation::factory()->create();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'SecurePass123!@',
            'password_confirmation' => 'SecurePass123!@',
            'org_id' => $organisation->id,
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'access_token',
                'token_type',
                'expires_in',
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'john@example.com',
        ]);
    }

    /**
     * Regression test: the previous regex's character class
     * ([A-Za-z\d@$!%*?&]) silently rejected any password using a special
     * character outside that closed list — '#' being the reported case —
     * even though it otherwise met every strength requirement. Replaced with
     * Laravel's native Password::min()->mixedCase()->numbers()->symbols(),
     * which accepts any standard symbol.
     */
    public function test_user_can_register_with_a_password_containing_hash(): void
    {
        $organisation = Organisation::factory()->create();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'password' => 'Amenuveve@#2007',
            'password_confirmation' => 'Amenuveve@#2007',
            'org_id' => $organisation->id,
        ]);

        $response->assertStatus(201);
    }

    /**
     * Single-tenant reality: a self-registering user (the mobile "Sign up"
     * flow) has no organisation picker — org_id is optional and defaults to
     * the deployment's one organisation.
     */
    public function test_registering_without_an_org_id_defaults_to_the_only_organisation(): void
    {
        $organisation = Organisation::factory()->create();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'SecurePass123!@',
            'password_confirmation' => 'SecurePass123!@',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('users', [
            'email' => 'john@example.com',
            'org_id' => $organisation->id,
            'role' => 'field_agent',
        ]);
    }

    /**
     * Self-registration must never let someone grant themselves an
     * elevated role — only field_agent, matching AuthController::register's
     * default. Any other role requires an admin (UserController::store).
     */
    public function test_cannot_self_register_as_an_elevated_role(): void
    {
        $organisation = Organisation::factory()->create();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'SecurePass123!@',
            'password_confirmation' => 'SecurePass123!@',
            'org_id' => $organisation->id,
            'role' => 'super_admin',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors('role');
    }

    /**
     * Test user cannot register with weak password
     */
    public function test_user_cannot_register_with_weak_password(): void
    {
        $organisation = Organisation::factory()->create();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'weak',
            'password_confirmation' => 'weak',
            'org_id' => $organisation->id,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    /**
     * Test user can login
     */
    public function test_user_can_login(): void
    {
        $organisation = Organisation::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'org_id' => $organisation->id,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'test@example.com',
            'password' => 'password',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'access_token',
                'token_type',
            ]);
    }

    /**
     * Test user cannot login with wrong password
     */
    public function test_user_cannot_login_with_wrong_password(): void
    {
        $organisation = Organisation::factory()->create();
        User::factory()->create([
            'email' => 'test@example.com',
            'org_id' => $organisation->id,
        ]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'test@example.com',
            'password' => 'wrong_password',
        ]);

        $response->assertStatus(401);
    }

    /**
     * Test user can get profile when authenticated
     */
    public function test_user_can_get_profile(): void
    {
        $organisation = Organisation::factory()->create();
        $user = User::factory()->create([
            'org_id' => $organisation->id,
        ]);

        Sanctum::actingAs($user, ['*']);
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'email' => $user->email,
                    'name' => $user->name,
                ],
            ]);
    }

    /**
     * Test unauthenticated user cannot get profile
     */
    public function test_unauthenticated_user_cannot_get_profile(): void
    {
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertStatus(401);
    }

    /**
     * Test user can logout
     */
    public function test_user_can_logout(): void
    {
        $organisation = Organisation::factory()->create();
        $user = User::factory()->create([
            'org_id' => $organisation->id,
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/v1/auth/logout');

        $response->assertStatus(200);
    }

    /**
     * Test user can refresh token
     */
    public function test_user_can_refresh_token(): void
    {
        $organisation = Organisation::factory()->create();
        $user = User::factory()->create([
            'org_id' => $organisation->id,
        ]);

        Sanctum::actingAs($user, ['*']);
        $response = $this->postJson('/api/v1/auth/refresh', [
                'refresh_token' => 'dummy_token'
            ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'access_token',
                'token_type',
            ]);
    }
}
