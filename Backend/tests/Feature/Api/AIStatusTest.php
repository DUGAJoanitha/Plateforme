<?php

namespace Tests\Feature\Api;

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Settings Priority 5: read-only AI status indicator, so the Settings page
 * can show whether the app is actually calling a configured provider or
 * silently falling back to AIService's mock analysis.
 */
class AIStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.gemini.key' => '', 'services.openai.key' => '']);
    }

    private function loginAs(string $role = 'coordinator'): User
    {
        $org = Organisation::factory()->create();
        $user = User::factory()->create(['role' => $role, 'org_id' => $org->id]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    public function test_status_reports_mock_when_no_provider_key_is_configured(): void
    {
        $this->loginAs();

        $this->getJson('/api/v1/ai/status')
            ->assertStatus(200)
            ->assertJsonPath('data.mock', true)
            ->assertJsonPath('data.provider', null);
    }

    public function test_status_reports_the_configured_provider_when_a_key_is_present(): void
    {
        config(['services.openai.key' => 'test-key']);
        $this->loginAs();

        $this->getJson('/api/v1/ai/status')
            ->assertStatus(200)
            ->assertJsonPath('data.mock', false)
            ->assertJsonPath('data.provider', 'openai');
    }

    public function test_gemini_is_preferred_over_openai_when_both_keys_are_present(): void
    {
        config(['services.gemini.key' => 'gemini-key', 'services.openai.key' => 'openai-key']);
        $this->loginAs();

        $this->getJson('/api/v1/ai/status')
            ->assertStatus(200)
            ->assertJsonPath('data.provider', 'gemini');
    }
}
