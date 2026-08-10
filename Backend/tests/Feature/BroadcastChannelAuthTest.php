<?php

namespace Tests\Feature;

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Reverb Priority 5: private channel authorization via POST /api/broadcasting/auth.
 * The one rule explicitly called out by the spec — a user from another
 * organisation must never be able to subscribe to organisation.{orgId} that
 * isn't their own — is covered here, alongside the user.{id} channel.
 */
class BroadcastChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        // phpunit.xml forces BROADCAST_CONNECTION=log globally so every other
        // test's NotificationCreated dispatch is a harmless no-op — but
        // LogBroadcaster::auth() is *also* a no-op (always "authorizes"),
        // which would make every assertion in this file pass vacuously.
        // Only this file needs the real channel-authorization logic
        // (verifyUserCanAccessChannel), which 'reverb' shares with 'pusher'
        // and never touches the network, so no live server is needed.
        //
        // This MUST happen before parent::setUp() (which boots a fresh app):
        // Broadcast::channel() in routes/channels.php registers onto whichever
        // driver is the default AT BOOT TIME (each named driver is a separate
        // instance with its own channel registry — see BroadcastManager::
        // driver()), so overriding config() only after boot would register
        // the channels on 'log' while auth() runs against a channel-less
        // 'reverb' instance, denying every request.
        putenv('BROADCAST_CONNECTION=reverb');
        $_ENV['BROADCAST_CONNECTION'] = 'reverb';
        $_SERVER['BROADCAST_CONNECTION'] = 'reverb';

        parent::setUp();
    }

    protected function tearDown(): void
    {
        // Undo the process-global env override from setUp() — putenv()/$_ENV
        // persist across test classes in the same PHPUnit process, and every
        // other test relies on phpunit.xml's BROADCAST_CONNECTION=log to keep
        // NotificationCreated a harmless no-op instead of a real network call.
        putenv('BROADCAST_CONNECTION=log');
        $_ENV['BROADCAST_CONNECTION'] = 'log';
        $_SERVER['BROADCAST_CONNECTION'] = 'log';

        parent::tearDown();
    }

    private function authorize(User $user, string $channel): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($user, ['*']);

        return $this->postJson('/api/broadcasting/auth', [
            'channel_name' => $channel,
            'socket_id' => '1234.1234',
        ]);
    }

    public function test_user_can_subscribe_to_their_own_private_channel(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);

        $this->authorize($user, "private-user.{$user->id}")->assertStatus(200);
    }

    public function test_user_cannot_subscribe_to_another_users_private_channel(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);
        $other = User::factory()->create(['org_id' => $org->id]);

        $this->authorize($user, "private-user.{$other->id}")->assertStatus(403);
    }

    public function test_user_can_subscribe_to_their_own_organisations_channel(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);

        $this->authorize($user, "private-organisation.{$org->id}")->assertStatus(200);
    }

    /**
     * The explicit rule from the spec: a user from another organisation must
     * never subscribe to an organisation.{orgId} channel that isn't theirs.
     */
    public function test_user_cannot_subscribe_to_another_organisations_channel(): void
    {
        $org = Organisation::factory()->create();
        $otherOrg = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);

        $this->authorize($user, "private-organisation.{$otherOrg->id}")->assertStatus(403);
    }

    public function test_super_admin_can_subscribe_to_any_organisations_channel(): void
    {
        $org = Organisation::factory()->create();
        $otherOrg = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        $this->authorize($superAdmin, "private-organisation.{$otherOrg->id}")->assertStatus(200);
    }

    public function test_unauthenticated_request_cannot_authorize_any_channel(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id]);

        $this->postJson('/api/broadcasting/auth', [
            'channel_name' => "private-user.{$user->id}",
            'socket_id' => '1234.1234',
        ])->assertStatus(401);
    }
}
