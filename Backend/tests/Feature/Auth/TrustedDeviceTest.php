<?php

namespace Tests\Feature\Auth;

use App\Models\Organisation;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Adaptive 2FA: "remember this device" at OTP verification issues a
 * device_token; a subsequent login from that same device skips the OTP step
 * entirely for 30 days (see TrustedDeviceService and AuthController::login()).
 */
class TrustedDeviceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->user = User::factory()->create(['org_id' => $org->id, 'two_factor_enabled' => true]);
    }

    private function loginAndGetOtp(): string
    {
        Notification::fake();

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'password',
        ]);

        $sentCode = null;
        Notification::assertSentTo($this->user, TwoFactorCodeNotification::class, function ($notification) use (&$sentCode) {
            $sentCode = $notification->code;

            return true;
        });

        return $sentCode;
    }

    public function test_verifying_otp_without_remember_device_returns_no_device_token(): void
    {
        Notification::fake();
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'password',
        ]);
        $tempToken = $login->json('temp_token');
        $code = $this->loginAndGetOtp();

        $verify = $this->withHeader('Authorization', "Bearer {$tempToken}")
            ->postJson('/api/v1/auth/2fa/verify', ['code' => $code]);

        $verify->assertStatus(200)->assertJsonPath('device_token', null);
        $this->assertDatabaseCount('trusted_devices', 0);
    }

    public function test_verifying_otp_with_remember_device_creates_a_trusted_device_and_returns_a_token(): void
    {
        Notification::fake();
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'password',
        ]);
        $tempToken = $login->json('temp_token');
        $code = $this->loginAndGetOtp();

        $verify = $this->withHeader('Authorization', "Bearer {$tempToken}")
            ->postJson('/api/v1/auth/2fa/verify', ['code' => $code, 'remember_device' => true]);

        $verify->assertStatus(200);
        $deviceToken = $verify->json('device_token');

        $this->assertNotNull($deviceToken);
        $this->assertDatabaseCount('trusted_devices', 1);
        $this->assertDatabaseHas('trusted_devices', [
            'user_id' => $this->user->id,
            'token_hash' => hash('sha256', $deviceToken),
        ]);
    }

    public function test_login_from_a_trusted_device_skips_otp_entirely(): void
    {
        Notification::fake();
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'password',
        ]);
        $tempToken = $login->json('temp_token');
        $code = $this->loginAndGetOtp();

        $verify = $this->withHeader('Authorization', "Bearer {$tempToken}")
            ->postJson('/api/v1/auth/2fa/verify', ['code' => $code, 'remember_device' => true]);
        $deviceToken = $verify->json('device_token');

        Notification::fake();

        $secondLogin = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'password',
            'device_token' => $deviceToken,
        ]);

        $secondLogin->assertStatus(200)
            ->assertJsonMissing(['requires_2fa' => true])
            ->assertJsonStructure(['access_token']);

        Notification::assertNothingSent();
    }

    public function test_login_with_an_unknown_device_token_still_requires_otp(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $this->user->email,
            'password' => 'password',
            'device_token' => 'not-a-real-token',
        ]);

        $response->assertStatus(202)->assertJson(['requires_2fa' => true]);
    }

    public function test_user_can_list_and_forget_their_own_trusted_devices(): void
    {
        Sanctum::actingAs($this->user, ['*']);
        $device = TrustedDevice::create([
            'user_id' => $this->user->id,
            'token_hash' => hash('sha256', 'irrelevant'),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'last_used_at' => now(),
        ]);

        $this->getJson('/api/v1/auth/trusted-devices')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->deleteJson("/api/v1/auth/trusted-devices/{$device->id}")->assertStatus(200);
        $this->assertDatabaseMissing('trusted_devices', ['id' => $device->id]);
    }

    public function test_user_cannot_forget_another_users_trusted_device(): void
    {
        $otherOrg = Organisation::factory()->create();
        $otherUser = User::factory()->create(['org_id' => $otherOrg->id]);
        $device = TrustedDevice::create([
            'user_id' => $otherUser->id,
            'token_hash' => hash('sha256', 'irrelevant'),
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $this->deleteJson("/api/v1/auth/trusted-devices/{$device->id}")->assertStatus(404);
        $this->assertDatabaseHas('trusted_devices', ['id' => $device->id]);
    }
}
