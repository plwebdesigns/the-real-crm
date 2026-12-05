<?php

namespace Tests\Feature;

use App\Models\ActionPlan;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ActionPlanPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_office_admin_can_manage_plans_at_their_office(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $plan = ActionPlan::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertTrue($admin->can('viewAny', ActionPlan::class));
        $this->assertTrue($admin->can('create', ActionPlan::class));
        $this->assertTrue($admin->can('view', $plan));
        $this->assertTrue($admin->can('update', $plan));
        $this->assertTrue($admin->can('delete', $plan));
        $this->assertTrue($admin->can('deleteAny', ActionPlan::class));
    }

    public function test_office_admin_cannot_manage_another_offices_plan_or_a_firm_wide_plan(): void
    {
        $admin = User::factory()->admin()->create();
        $otherOffice = ActionPlan::factory()->create();
        $firmWide = ActionPlan::factory()->firmWide()->create();

        $this->assertFalse($admin->can('view', $otherOffice));
        $this->assertFalse($admin->can('update', $otherOffice));
        $this->assertFalse($admin->can('delete', $otherOffice));
        $this->assertFalse($admin->can('view', $firmWide));
        $this->assertFalse($admin->can('update', $firmWide));
        $this->assertFalse($admin->can('delete', $firmWide));
    }

    public function test_super_admin_can_manage_office_and_firm_wide_plans(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $plan = ActionPlan::factory()->create();
        $firmWide = ActionPlan::factory()->firmWide()->create();

        $this->assertTrue($admin->can('viewAny', ActionPlan::class));
        $this->assertTrue($admin->can('create', ActionPlan::class));
        $this->assertTrue($admin->can('view', $plan));
        $this->assertTrue($admin->can('update', $plan));
        $this->assertTrue($admin->can('delete', $plan));
        $this->assertTrue($admin->can('view', $firmWide));
        $this->assertTrue($admin->can('update', $firmWide));
        $this->assertTrue($admin->can('delete', $firmWide));
    }

    public function test_agent_cannot_manage_plans(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $plan = ActionPlan::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertFalse($agent->can('viewAny', ActionPlan::class));
        $this->assertFalse($agent->can('create', ActionPlan::class));
        $this->assertFalse($agent->can('view', $plan));
        $this->assertFalse($agent->can('update', $plan));
        $this->assertFalse($agent->can('delete', $plan));
        $this->assertFalse($agent->can('deleteAny', ActionPlan::class));
    }

    public function test_broker_can_manage_office_and_firm_wide_plans(): void
    {
        $broker = User::factory()->broker()->create();
        $plan = ActionPlan::factory()->create();
        $firmWide = ActionPlan::factory()->firmWide()->create();

        $this->assertTrue($broker->can('viewAny', ActionPlan::class));
        $this->assertTrue($broker->can('create', ActionPlan::class));
        $this->assertTrue($broker->can('view', $plan));
        $this->assertTrue($broker->can('view', $firmWide));
        $this->assertTrue($broker->can('update', $plan));
        $this->assertTrue($broker->can('update', $firmWide));
        $this->assertTrue($broker->can('delete', $firmWide));
        $this->assertTrue($broker->can('deleteAny', ActionPlan::class));
    }
}
