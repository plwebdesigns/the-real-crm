<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Location;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class TaskPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_members_can_manage_tasks_for_leads_at_their_location(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()
            ->for(Lead::factory()->recycle($user->location))
            ->create();

        $this->assertTrue($user->can('viewAny', Task::class));
        $this->assertTrue($user->can('create', Task::class));
        $this->assertTrue($user->can('view', $task));
        $this->assertTrue($user->can('update', $task));
        $this->assertTrue($user->can('delete', $task));
    }

    public function test_members_cannot_manage_tasks_for_leads_at_another_location(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create();

        $this->assertFalse($user->can('view', $task));
        $this->assertFalse($user->can('update', $task));
        $this->assertFalse($user->can('delete', $task));
    }

    public function test_super_admin_can_manage_tasks_at_any_location(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $task = Task::factory()->create();

        $this->assertTrue($admin->can('viewAny', Task::class));
        $this->assertTrue($admin->can('create', Task::class));
        $this->assertTrue($admin->can('view', $task));
        $this->assertTrue($admin->can('update', $task));
        $this->assertTrue($admin->can('delete', $task));
    }

    public function test_broker_can_manage_a_task_in_any_office(): void
    {
        $broker = User::factory()->broker()->create();
        $task = Task::factory()->create();

        $this->assertTrue($broker->can('viewAny', Task::class));
        $this->assertTrue($broker->can('create', Task::class));
        $this->assertTrue($broker->can('view', $task));
        $this->assertTrue($broker->can('update', $task));
        $this->assertTrue($broker->can('delete', $task));
        $this->assertTrue($broker->can('deleteAny', Task::class));
    }

    public function test_office_manager_can_manage_tasks_for_leads_in_their_office(): void
    {
        $manager = User::factory()->officeManager()->create();
        $task = Task::factory()
            ->for(Lead::factory()->recycle($manager->location))
            ->create();

        $this->assertTrue($manager->can('view', $task));
        $this->assertTrue($manager->can('update', $task));
        $this->assertTrue($manager->can('delete', $task));
    }

    public function test_agent_tasks_follow_the_lead_when_the_office_limits_leads(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $mine = Lead::factory()->recycle($location)->create();
        $mine->agents()->attach($agent);
        $theirs = Lead::factory()->recycle($location)->create();
        $theirs->agents()->attach($teammate);
        $unassigned = Lead::factory()->recycle($location)->create();
        $myTask = Task::factory()->for($mine)->create();
        $theirTask = Task::factory()->for($theirs)->create();
        $queued = Task::factory()->for($unassigned)->create([
            'user_id' => null,
            'needs_admin_assignment' => true,
        ]);

        $this->assertTrue($agent->can('view', $myTask));
        $this->assertTrue($agent->can('update', $myTask));
        $this->assertTrue($agent->can('delete', $myTask));
        $this->assertFalse($agent->can('view', $theirTask));
        $this->assertFalse($agent->can('update', $theirTask));
        $this->assertFalse($agent->can('view', $queued));
        $this->assertTrue($manager->can('view', $queued));
        $this->assertTrue($manager->can('update', $queued));
    }

    public function test_agent_sees_a_teammates_task_when_the_office_shares_leads(): void
    {
        $location = Location::factory()->create(['agents_see_own_leads_only' => false]);
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $theirs = Lead::factory()->recycle($location)->create();
        $theirs->agents()->attach($teammate);
        $task = Task::factory()->for($theirs)->create();

        $this->assertTrue($agent->can('view', $task));
        $this->assertTrue($agent->can('update', $task));
    }
}
