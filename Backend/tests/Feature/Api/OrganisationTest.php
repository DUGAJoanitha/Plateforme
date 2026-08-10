<?php

namespace Tests\Feature\Api;

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrganisationTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_list_organisations(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);
        Organisation::factory()->count(2)->create();

        Sanctum::actingAs($superAdmin, ['*']);

        $this->getJson('/api/v1/organisations')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data');
    }

    public function test_non_super_admin_cannot_list_organisations(): void
    {
        $org = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);

        Sanctum::actingAs($coordinator, ['*']);

        $this->getJson('/api/v1/organisations')->assertStatus(403);
    }

    public function test_super_admin_can_create_organisation(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        Sanctum::actingAs($superAdmin, ['*']);

        $response = $this->postJson('/api/v1/organisations', [
            'name' => 'Nouvelle ONG',
            'type' => 'NGO',
            'country' => 'Togo',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('organisations', ['name' => 'Nouvelle ONG']);
    }

    public function test_non_super_admin_cannot_create_organisation(): void
    {
        $org = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);

        Sanctum::actingAs($coordinator, ['*']);

        $this->postJson('/api/v1/organisations', [
            'name' => 'Nouvelle ONG',
            'type' => 'NGO',
        ])->assertStatus(403);
    }

    public function test_super_admin_can_update_and_delete_organisation(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);
        $target = Organisation::factory()->create();

        Sanctum::actingAs($superAdmin, ['*']);

        $this->putJson("/api/v1/organisations/{$target->id}", ['name' => 'Renamed Org'])
            ->assertStatus(200);
        $this->assertDatabaseHas('organisations', ['id' => $target->id, 'name' => 'Renamed Org']);

        $this->deleteJson("/api/v1/organisations/{$target->id}")->assertStatus(200);
        $this->assertSoftDeleted('organisations', ['id' => $target->id]);
    }

    public function test_user_can_view_own_organisation_but_not_others(): void
    {
        $ownOrg = Organisation::factory()->create();
        $otherOrg = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $ownOrg->id, 'role' => 'coordinator']);

        Sanctum::actingAs($user, ['*']);

        $this->getJson("/api/v1/organisations/{$ownOrg->id}")->assertStatus(200);
        $this->getJson("/api/v1/organisations/{$otherOrg->id}")->assertStatus(403);
    }

    public function test_validation_rule_defaults_to_500000_when_none_configured(): void
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['org_id' => $org->id, 'role' => 'accountant']);

        Sanctum::actingAs($user, ['*']);

        $this->getJson("/api/v1/organisations/{$org->id}/validation-rules")
            ->assertStatus(200)
            ->assertJsonPath('data.threshold_amount', 500000)
            ->assertJsonPath('data.active', true);
    }

    public function test_super_admin_can_update_validation_rule(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        Sanctum::actingAs($superAdmin, ['*']);

        $this->putJson("/api/v1/organisations/{$org->id}/validation-rules", [
            'threshold_amount' => 750000,
            'active' => true,
        ])->assertStatus(200);

        $this->getJson("/api/v1/organisations/{$org->id}/validation-rules")
            ->assertJsonPath('data.threshold_amount', '750000.00');

        $this->assertDatabaseHas('validation_rules', ['organisation_id' => $org->id, 'threshold_amount' => 750000]);
    }

    public function test_non_super_admin_cannot_update_validation_rule(): void
    {
        $org = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);

        Sanctum::actingAs($coordinator, ['*']);

        $this->putJson("/api/v1/organisations/{$org->id}/validation-rules", [
            'threshold_amount' => 750000,
        ])->assertStatus(403);
    }

    // ── Settings Priority 6: sector modifiable + logo ──────────────────────

    public function test_super_admin_can_change_the_organisations_sector(): void
    {
        $org = Organisation::factory()->create(['sector' => 'ngo']);
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        Sanctum::actingAs($superAdmin, ['*']);

        $this->putJson("/api/v1/organisations/{$org->id}", ['sector' => 'government'])
            ->assertStatus(200)
            ->assertJsonPath('data.sector', 'government');

        $this->assertDatabaseHas('organisations', ['id' => $org->id, 'sector' => 'government']);
    }

    public function test_updating_sector_rejects_an_unknown_value(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        Sanctum::actingAs($superAdmin, ['*']);

        $this->putJson("/api/v1/organisations/{$org->id}", ['sector' => 'not-a-real-sector'])
            ->assertStatus(422);
    }

    public function test_super_admin_can_upload_the_organisations_logo(): void
    {
        Storage::fake('public');
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        Sanctum::actingAs($superAdmin, ['*']);

        $file = UploadedFile::fake()->image('logo.png');
        $response = $this->post("/api/v1/organisations/{$org->id}/logo", ['logo' => $file]);

        $response->assertStatus(200)->assertJsonStructure(['data' => ['logo_url']]);

        $org->refresh();
        $this->assertNotNull($org->logo_path);
        Storage::disk('public')->assertExists($org->logo_path);
    }

    public function test_non_super_admin_cannot_upload_logo(): void
    {
        Storage::fake('public');
        $org = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);

        Sanctum::actingAs($coordinator, ['*']);

        $this->post("/api/v1/organisations/{$org->id}/logo", ['logo' => UploadedFile::fake()->image('logo.png')])
            ->assertStatus(403);
    }

    // ── Settings Priority 7: sector preset exposure ────────────────────────

    public function test_organisation_resource_exposes_the_full_sector_preset(): void
    {
        $org = Organisation::factory()->create(['sector' => 'ngo']);
        $user = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);

        Sanctum::actingAs($user, ['*']);

        $this->getJson("/api/v1/organisations/{$org->id}")
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => ['sector_preset' => ['label', 'beneficiary_label', 'kpi_templates', 'risk_categories', 'extra_fields']],
            ]);
    }
}
