<?php

namespace Tests\Feature\Api;

use App\Models\Organisation;
use App\Models\User;
use App\Notifications\UserInvitedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserTest extends TestCase
{
    use RefreshDatabase;

    public function test_coordinator_can_list_users_in_own_org_only(): void
    {
        $org = Organisation::factory()->create();
        $otherOrg = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        User::factory()->count(2)->create(['org_id' => $org->id]);
        User::factory()->count(3)->create(['org_id' => $otherOrg->id]);

        Sanctum::actingAs($coordinator, ['*']);

        // coordinator itself + 2 others in the same org = 3
        $this->getJson('/api/v1/users')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data');
    }

    public function test_field_agent_cannot_list_users(): void
    {
        $org = Organisation::factory()->create();
        $fieldAgent = User::factory()->create(['org_id' => $org->id, 'role' => 'field_agent']);

        Sanctum::actingAs($fieldAgent, ['*']);

        $this->getJson('/api/v1/users')->assertStatus(403);
    }

    public function test_coordinator_can_create_user_in_own_org_only(): void
    {
        $org = Organisation::factory()->create();
        $otherOrg = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);

        Sanctum::actingAs($coordinator, ['*']);

        $response = $this->postJson('/api/v1/users', [
            'name' => 'Nouvel Agent',
            'email' => 'nouvel.agent@test.com',
            'role' => 'field_agent',
            'org_id' => $otherOrg->id, // should be ignored/forced to coordinator's own org
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('users', [
            'email' => 'nouvel.agent@test.com',
            'org_id' => $org->id,
        ]);
    }

    /**
     * The invite form no longer collects a password at all — the admin used
     * to have to invent a "temporary password" and communicate it out of
     * band, with no email ever sent. Now the backend generates a strong
     * random password itself and emails it directly to the new member.
     */
    public function test_creating_a_user_without_a_password_generates_one_and_emails_it(): void
    {
        Notification::fake();

        $org = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->postJson('/api/v1/users', [
            'name' => 'Nouvel Agent',
            'email' => 'invited.agent@test.com',
            'role' => 'field_agent',
        ])->assertStatus(201);

        $user = User::where('email', 'invited.agent@test.com')->firstOrFail();
        $this->assertTrue($user->must_change_password);
        $this->assertNotNull($user->password);

        Notification::assertSentTo($user, UserInvitedNotification::class);
    }

    /**
     * The password mailed to the new member must actually be the one stored
     * (hashed) for their account — not a decoy — so they can really log in
     * with what they received.
     */
    public function test_the_emailed_temporary_password_actually_logs_the_member_in(): void
    {
        Notification::fake();

        $org = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($coordinator, ['*']);

        $this->postJson('/api/v1/users', [
            'name' => 'Nouvel Agent',
            'email' => 'invited.agent2@test.com',
            'role' => 'field_agent',
        ])->assertStatus(201);

        $user = User::where('email', 'invited.agent2@test.com')->firstOrFail();

        $sentPassword = null;
        Notification::assertSentTo($user, UserInvitedNotification::class, function ($notification) use (&$sentPassword) {
            $sentPassword = $notification->temporaryPassword;

            return true;
        });

        $this->assertNotNull($sentPassword);
        $this->assertTrue(Hash::check($sentPassword, $user->password));
    }

    public function test_coordinator_cannot_create_super_admin(): void
    {
        $org = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);

        Sanctum::actingAs($coordinator, ['*']);

        $this->postJson('/api/v1/users', [
            'name' => 'Voleur de droits',
            'email' => 'escalation@test.com',
            'role' => 'super_admin',
        ])->assertStatus(403);
    }

    /**
     * Priority 0 of the mono-organisation correction: this app is a single
     * tenant, not a multi-org SaaS — the created user always lands in the
     * creating admin's own organisation, and org_id is never accepted from
     * the client (previously required it, causing a 422 from settings.vue's
     * invite form, which never sends it).
     */
    public function test_super_admin_can_create_user_without_supplying_org_id(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        Sanctum::actingAs($superAdmin, ['*']);

        $this->postJson('/api/v1/users', [
            'name' => 'Coordinateur Cible',
            'email' => 'coord.target@test.com',
            'role' => 'coordinator',
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', [
            'email' => 'coord.target@test.com',
            'org_id' => $org->id,
        ]);
    }

    public function test_super_admin_cannot_place_a_new_user_in_a_different_org(): void
    {
        $org = Organisation::factory()->create();
        $otherOrg = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        Sanctum::actingAs($superAdmin, ['*']);

        $this->postJson('/api/v1/users', [
            'name' => 'Coordinateur Cible',
            'email' => 'coord.target@test.com',
            'role' => 'coordinator',
            'org_id' => $otherOrg->id, // must be ignored — always forced to the actor's own org
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', [
            'email' => 'coord.target@test.com',
            'org_id' => $org->id,
        ]);
    }

    public function test_coordinator_cannot_update_user_from_another_org(): void
    {
        $org = Organisation::factory()->create();
        $otherOrg = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        $target = User::factory()->create(['org_id' => $otherOrg->id]);

        Sanctum::actingAs($coordinator, ['*']);

        $this->putJson("/api/v1/users/{$target->id}", ['name' => 'Renamed'])
            ->assertStatus(403);
    }

    public function test_destroy_deactivates_user_instead_of_deleting(): void
    {
        $org = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        $target = User::factory()->create(['org_id' => $org->id, 'is_active' => true]);

        Sanctum::actingAs($coordinator, ['*']);

        $this->deleteJson("/api/v1/users/{$target->id}")->assertStatus(200);

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'is_active' => false,
        ]);
    }

    public function test_user_cannot_delete_own_account_through_this_endpoint(): void
    {
        $org = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);

        Sanctum::actingAs($coordinator, ['*']);

        $this->deleteJson("/api/v1/users/{$coordinator->id}")->assertStatus(403);
    }

    /**
     * Settings Priority 3: the Settings page's Profile/Notifications tabs
     * save through this same endpoint (self-update) — only super_admin visits
     * /settings (Priority 1), and UserPolicy::update already grants super_admin
     * unconditional access, including to their own account.
     */
    public function test_super_admin_can_update_their_own_profile_and_notification_preferences(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        Sanctum::actingAs($superAdmin, ['*']);

        $this->putJson("/api/v1/users/{$superAdmin->id}", [
            'name' => 'Nouveau Nom',
            'phone' => '+228 90 00 00 00',
            'bio' => 'Responsable plateforme',
            'notification_preferences' => ['email_alerts' => true, 'weekly_report' => false],
        ])->assertStatus(200)->assertJsonPath('data.name', 'Nouveau Nom');

        $this->assertDatabaseHas('users', ['id' => $superAdmin->id, 'name' => 'Nouveau Nom', 'phone' => '+228 90 00 00 00']);
        $superAdmin->refresh();
        $this->assertSame(['email_alerts' => true, 'weekly_report' => false], $superAdmin->notification_preferences);
    }

    /**
     * Modifier/Supprimer audit correction (Priority 5): the Team tab's full
     * edit form saves name/phone/email through this same endpoint — email
     * wasn't previously accepted here at all, causing a silent no-op.
     */
    public function test_super_admin_can_update_a_members_email(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);
        $member = User::factory()->create(['org_id' => $org->id, 'role' => 'field_agent', 'email' => 'old@test.com']);

        Sanctum::actingAs($superAdmin, ['*']);

        $this->putJson("/api/v1/users/{$member->id}", ['email' => 'new@test.com'])
            ->assertStatus(200)
            ->assertJsonPath('data.email', 'new@test.com');

        $this->assertDatabaseHas('users', ['id' => $member->id, 'email' => 'new@test.com']);
    }

    public function test_updating_email_rejects_a_duplicate(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);
        $existing = User::factory()->create(['org_id' => $org->id, 'email' => 'taken@test.com']);
        $member = User::factory()->create(['org_id' => $org->id]);

        Sanctum::actingAs($superAdmin, ['*']);

        $this->putJson("/api/v1/users/{$member->id}", ['email' => 'taken@test.com'])
            ->assertStatus(422);
    }

    /**
     * Settings > Profil is open to every role now, not just super_admin —
     * a partner (or any non-admin) can save their own name/notification
     * preferences through this same self-service endpoint.
     */
    public function test_any_role_can_update_their_own_basic_profile_fields(): void
    {
        $org = Organisation::factory()->create();
        $partner = User::factory()->create(['org_id' => $org->id, 'role' => 'partner']);

        Sanctum::actingAs($partner, ['*']);

        $this->putJson("/api/v1/users/{$partner->id}", [
            'name' => 'Nouveau Nom Bailleur',
            'notification_preferences' => ['email_alerts' => true],
        ])->assertStatus(200)->assertJsonPath('data.name', 'Nouveau Nom Bailleur');

        $this->assertDatabaseHas('users', ['id' => $partner->id, 'name' => 'Nouveau Nom Bailleur']);
    }

    /**
     * The self-service path (no admin authority over the target) must never
     * accept role/is_active — those keys are silently dropped rather than
     * causing a 422, matching Laravel's normal "unlisted rule = ignored"
     * validate() behaviour, but the effect (no privilege escalation through
     * your own profile form) is what actually matters here.
     */
    public function test_self_service_profile_update_cannot_change_role_or_is_active(): void
    {
        $org = Organisation::factory()->create();
        $agent = User::factory()->create(['org_id' => $org->id, 'role' => 'field_agent', 'is_active' => true]);

        Sanctum::actingAs($agent, ['*']);

        $this->putJson("/api/v1/users/{$agent->id}", [
            'name' => 'Toujours Agent',
            'role' => 'super_admin',
            'is_active' => false,
        ])->assertStatus(200);

        $agent->refresh();
        $this->assertSame('field_agent', $agent->role);
        $this->assertTrue((bool) $agent->is_active);
        $this->assertSame('Toujours Agent', $agent->name);
    }

    /**
     * Priority 5: a deactivated member can be brought back via the same
     * PUT endpoint, setting is_active back to true (the "Réactiver" button).
     */
    public function test_super_admin_can_reactivate_a_deactivated_member(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);
        $member = User::factory()->create(['org_id' => $org->id, 'is_active' => false]);

        Sanctum::actingAs($superAdmin, ['*']);

        $this->putJson("/api/v1/users/{$member->id}", ['is_active' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('users', ['id' => $member->id, 'is_active' => true]);
    }
}
