<?php

namespace Tests\Feature\Auth;

use App\Models\Organisation;
use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->user = User::factory()->create(['org_id' => $org->id]);
    }

    public function test_enabling_2fa_emails_a_code_and_confirming_it_activates_2fa(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/auth/2fa/enable')->assertStatus(200);

        Notification::assertSentTo($this->user, TwoFactorCodeNotification::class);

        $sentCode = null;
        Notification::assertSentTo($this->user, TwoFactorCodeNotification::class, function ($notification) use (&$sentCode) {
            $sentCode = $notification->code;

            return true;
        });

        $response = $this->postJson('/api/v1/auth/2fa/verify-setup', ['code' => $sentCode]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'two_factor_enabled' => true,
        ]);
    }

    public function test_wrong_code_does_not_activate_2fa(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/auth/2fa/enable');

        $response = $this->postJson('/api/v1/auth/2fa/verify-setup', ['code' => '000000']);

        $response->assertStatus(422);
        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'two_factor_enabled' => false,
        ]);
    }

    public function test_login_with_2fa_enabled_requires_a_second_step(): void
    {
        Notification::fake();
        $this->user->update(['two_factor_enabled' => true]);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'password',
        ]);

        $response->assertStatus(202)
            ->assertJson(['requires_2fa' => true])
            ->assertJsonStructure(['temp_token']);

        Notification::assertSentTo($this->user, TwoFactorCodeNotification::class);
    }

    public function test_temp_token_cannot_access_other_protected_routes(): void
    {
        Notification::fake();
        $this->user->update(['two_factor_enabled' => true]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'password',
        ]);

        $tempToken = $login->json('temp_token');

        // The temp_token has no abilities, so it must be rejected by every
        // route except the 2FA verify/resend endpoints (abilities:* guard).
        $this->withHeader('Authorization', "Bearer {$tempToken}")
            ->getJson('/api/v1/auth/me')
            ->assertStatus(403);
    }

    public function test_verifying_the_correct_code_exchanges_temp_token_for_full_access(): void
    {
        Notification::fake();
        $this->user->update(['two_factor_enabled' => true]);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'password',
        ]);
        $tempToken = $login->json('temp_token');

        $sentCode = null;
        Notification::assertSentTo($this->user, TwoFactorCodeNotification::class, function ($notification) use (&$sentCode) {
            $sentCode = $notification->code;

            return true;
        });

        $verify = $this->withHeader('Authorization', "Bearer {$tempToken}")
            ->postJson('/api/v1/auth/2fa/verify', ['code' => $sentCode]);

        $verify->assertStatus(200)->assertJsonStructure(['access_token']);

        // The temp_token was consumed/replaced by a full-abilities token.
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $this->user->id,
            'name' => 'api-token',
            'abilities' => '["*"]',
        ]);
    }

    public function test_disabling_2fa_requires_correct_password(): void
    {
        $this->user->update(['two_factor_enabled' => true]);
        Sanctum::actingAs($this->user, ['*']);

        $this->postJson('/api/v1/auth/2fa/disable', ['password' => 'wrong-password'])
            ->assertStatus(422);

        $this->postJson('/api/v1/auth/2fa/disable', ['password' => 'password'])
            ->assertStatus(200);

        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'two_factor_enabled' => false,
        ]);
    }
}
