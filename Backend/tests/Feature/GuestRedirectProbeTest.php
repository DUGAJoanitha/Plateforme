<?php
namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuestRedirectProbeTest extends TestCase
{
    use RefreshDatabase;

    public function test_plain_unauthenticated_request_returns_401_not_500(): void
    {
        // Deliberately NOT using getJson()/postJson() — those force an
        // Accept: application/json header, which alone is enough to make
        // Laravel's Authenticate::redirectTo() skip the redirect regardless
        // of any bug. A plain get() reproduces what a client that doesn't
        // set that header (e.g. PowerShell's Invoke-RestMethod) actually sends.
        $response = $this->get('/api/v1/auth/me');

        $response->assertStatus(401);
    }
}
