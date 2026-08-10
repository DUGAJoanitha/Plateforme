<?php

namespace Tests\Feature\Api;

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "Enregistrer la vue" du sous-onglet Calendrier de Mon travail — persistance
 * de la dernière vue choisie (équipe/personnel, mode, filtre projet, masquage
 * des propres échéances), scopée par utilisateur.
 */
class MyWorkCalendarPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $org = Organisation::factory()->create();
        $this->user = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        Sanctum::actingAs($this->user, ['*']);
    }

    public function test_returns_null_when_nothing_was_ever_saved(): void
    {
        $this->getJson('/api/v1/my-work/calendar-preferences')
            ->assertStatus(200)
            ->assertJsonPath('data', null);
    }

    public function test_can_save_and_reload_the_current_view(): void
    {
        $payload = [
            'view' => 'team',
            'view_mode' => 'week',
            'selected_project_ids' => [3, 7],
            'hide_own_events' => true,
        ];

        $this->putJson('/api/v1/my-work/calendar-preferences', $payload)
            ->assertStatus(200)
            ->assertJson(['data' => $payload]);

        $this->getJson('/api/v1/my-work/calendar-preferences')
            ->assertStatus(200)
            ->assertJson(['data' => $payload]);

        $this->assertDatabaseHas('users', ['id' => $this->user->id]);
        $this->assertEquals($payload, $this->user->fresh()->calendar_preferences);
    }

    public function test_rejects_an_invalid_view_mode(): void
    {
        $this->putJson('/api/v1/my-work/calendar-preferences', [
            'view' => 'team',
            'view_mode' => 'yearly',
            'hide_own_events' => false,
        ])->assertStatus(422);
    }

    public function test_rejects_an_invalid_view(): void
    {
        $this->putJson('/api/v1/my-work/calendar-preferences', [
            'view' => 'everyone',
            'view_mode' => 'month',
            'hide_own_events' => false,
        ])->assertStatus(422);
    }

    public function test_preferences_are_scoped_per_user(): void
    {
        $this->putJson('/api/v1/my-work/calendar-preferences', [
            'view' => 'personal',
            'view_mode' => 'agenda',
            'hide_own_events' => false,
        ])->assertStatus(200);

        $otherUser = User::factory()->create(['org_id' => $this->user->org_id, 'role' => 'coordinator']);
        Sanctum::actingAs($otherUser, ['*']);

        $this->getJson('/api/v1/my-work/calendar-preferences')
            ->assertStatus(200)
            ->assertJsonPath('data', null);
    }
}
