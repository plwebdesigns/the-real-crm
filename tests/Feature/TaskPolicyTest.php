<?php

namespace Tests\Feature;

use App\Models\Lead;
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

    public function test_broker_can_view_a_task_in_any_office_and_cannot_change_it(): void
    {
        $broker = User::factory()->broker()->create();
        $task = Task::factory()->create();

        $this->assertTrue($broker->can('viewAny', Task::class));
        $this->assertFalse($broker->can('create', Task::class));
        $this->assertTrue($broker->can('view', $task));
        $this->assertFalse($broker->can('update', $task));
        $this->assertFalse($broker->can('delete', $task));
        $this->assertFalse($broker->can('deleteAny', Task::class));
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
}
