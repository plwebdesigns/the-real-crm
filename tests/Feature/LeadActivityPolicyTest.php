<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class LeadActivityPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_members_can_manage_activities_for_leads_at_their_location(): void
    {
        $location = Location::factory()->create();
        $user = User::factory()->for($location)->create();
        $activity = LeadActivity::factory()
            ->for(Lead::factory()->recycle($location))
            ->create();

        $this->assertTrue($user->can('viewAny', LeadActivity::class));
        $this->assertTrue($user->can('create', LeadActivity::class));
        $this->assertTrue($user->can('view', $activity));
        $this->assertTrue($user->can('update', $activity));
        $this->assertTrue($user->can('delete', $activity));
    }

    public function test_members_cannot_manage_activities_for_leads_at_another_location(): void
    {
        $user = User::factory()->create();
        $activity = LeadActivity::factory()->create();

        $this->assertFalse($user->can('view', $activity));
        $this->assertFalse($user->can('update', $activity));
        $this->assertFalse($user->can('delete', $activity));
    }

    public function test_super_admin_can_manage_activities_at_any_location(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $activity = LeadActivity::factory()->create();

        $this->assertTrue($admin->can('viewAny', LeadActivity::class));
        $this->assertTrue($admin->can('create', LeadActivity::class));
        $this->assertTrue($admin->can('view', $activity));
        $this->assertTrue($admin->can('update', $activity));
        $this->assertTrue($admin->can('delete', $activity));
    }

    public function test_broker_can_manage_an_activity_in_any_office(): void
    {
        $broker = User::factory()->broker()->create();
        $activity = LeadActivity::factory()->create();

        $this->assertTrue($broker->can('viewAny', LeadActivity::class));
        $this->assertTrue($broker->can('create', LeadActivity::class));
        $this->assertTrue($broker->can('view', $activity));
        $this->assertTrue($broker->can('update', $activity));
        $this->assertTrue($broker->can('delete', $activity));
    }

    public function test_agent_activities_follow_the_lead_when_the_office_limits_leads(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $mine = Lead::factory()->recycle($location)->create();
        $mine->agents()->attach($agent);
        $theirs = Lead::factory()->recycle($location)->create();
        $theirs->agents()->attach($teammate);
        $myActivity = LeadActivity::factory()->for($mine)->create();
        $theirActivity = LeadActivity::factory()->for($theirs)->create();

        $this->assertTrue($agent->can('view', $myActivity));
        $this->assertTrue($agent->can('update', $myActivity));
        $this->assertFalse($agent->can('view', $theirActivity));
        $this->assertFalse($agent->can('delete', $theirActivity));
    }

    public function test_agent_sees_a_teammates_activity_when_the_office_shares_leads(): void
    {
        $location = Location::factory()->create(['agents_see_own_leads_only' => false]);
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $theirs = Lead::factory()->recycle($location)->create();
        $theirs->agents()->attach($teammate);
        $activity = LeadActivity::factory()->for($theirs)->create();

        $this->assertTrue($agent->can('view', $activity));
        $this->assertTrue($agent->can('update', $activity));
    }
}
