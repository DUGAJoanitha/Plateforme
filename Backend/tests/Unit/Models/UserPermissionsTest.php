<?php

namespace Tests\Unit\Models;

use App\Models\Organisation;
use App\Models\User;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class UserPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_coordinator_and_se_manager_can_validate_field_data(): void
    {
        $org = Organisation::factory()->create();
        $coordinator = User::factory()->create(['org_id' => $org->id, 'role' => 'coordinator']);
        $seManager = User::factory()->create(['org_id' => $org->id, 'role' => 'se_manager']);
        $fieldAgent = User::factory()->create(['org_id' => $org->id, 'role' => 'field_agent']);

        $this->assertTrue($coordinator->can('validate_data'));
        $this->assertTrue($seManager->can('validate_data'));
        $this->assertFalse($fieldAgent->can('validate_data'));
    }

    /**
     * 'validate_expenses' used to live in the ad hoc permission map, but
     * expense validation is now gated for real by ExpensePolicy (see
     * FinancePermissionsTest::test_accountant_can_validate_regardless_of_amount)
     * — accountant no longer needs (or has) any string in this dead map.
     */
    public function test_accountant_has_no_leftover_ad_hoc_permissions(): void
    {
        $org = Organisation::factory()->create();
        $accountant = User::factory()->create(['org_id' => $org->id, 'role' => 'accountant']);

        $this->assertFalse($accountant->can('validate_expenses'));
        $this->assertFalse($accountant->can('view_budgets'));
    }

    public function test_super_admin_wildcard_still_grants_everything(): void
    {
        $org = Organisation::factory()->create();
        $superAdmin = User::factory()->create(['org_id' => $org->id, 'role' => 'super_admin']);

        $this->assertTrue($superAdmin->can('validate_data'));
        $this->assertTrue($superAdmin->can('anything_at_all'));
    }
}
