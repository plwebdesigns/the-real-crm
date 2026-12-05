<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class UserPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_super_admin_can_manage_users_at_any_location(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $otherSuperAdmin = User::factory()->superAdmin()->create();
        $agent = User::factory()->create();

        $this->assertTrue($admin->can('viewAny', User::class));
        $this->assertTrue($admin->can('create', User::class));
        $this->assertTrue($admin->can('view', $agent));
        $this->assertTrue($admin->can('update', $agent));
        $this->assertTrue($admin->can('delete', $agent));
        $this->assertTrue($admin->can('update', $otherSuperAdmin));
        $this->assertTrue($admin->can('deleteAny', User::class));
    }

    public function test_location_admin_can_manage_users_at_their_location(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $agent = User::factory()->for($location)->create();

        $this->assertTrue($admin->can('viewAny', User::class));
        $this->assertTrue($admin->can('create', User::class));
        $this->assertTrue($admin->can('view', $agent));
        $this->assertTrue($admin->can('update', $agent));
        $this->assertFalse($admin->can('delete', $agent));
        $this->assertFalse($admin->can('deleteAny', User::class));
        $this->assertTrue($admin->can('deactivate', $agent));
        $this->assertFalse($admin->can('reactivate', $agent));
    }

    public function test_office_manager_can_reactivate_an_agent_in_their_office(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->officeManager()->for($location)->create();
        $agent = User::factory()->for($location)->deactivated()->create();

        $this->assertFalse($admin->can('deactivate', $agent));
        $this->assertTrue($admin->can('reactivate', $agent));
    }

    public function test_office_manager_cannot_assign_another_role_or_edit_that_user(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->officeManager()->for($location)->create();
        $peer = User::factory()->officeManager()->for($location)->create();
        $broker = User::factory()->broker()->create();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->assertFalse($admin->can('view', $peer));
        $this->assertFalse($admin->can('update', $peer));
        $this->assertFalse($admin->can('update', $broker));
        $this->assertFalse($admin->can('update', $superAdmin));
        $this->assertFalse($admin->can('deactivate', $broker));
        $this->assertFalse($admin->can('deactivate', $superAdmin));
        $this->assertFalse($admin->can('deactivate', $admin));
    }

    public function test_broker_can_manage_users_the_way_a_super_admin_can(): void
    {
        $broker = User::factory()->broker()->create();
        $agent = User::factory()->create();
        $deactivated = User::factory()->deactivated()->create();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->assertTrue($broker->can('viewAny', User::class));
        $this->assertTrue($broker->can('view', $agent));
        $this->assertTrue($broker->can('create', User::class));
        $this->assertTrue($broker->can('update', $agent));
        $this->assertTrue($broker->can('update', $superAdmin));
        $this->assertTrue($broker->can('delete', $agent));
        $this->assertTrue($broker->can('deleteAny', User::class));
        $this->assertTrue($broker->can('deactivate', $agent));
        $this->assertTrue($broker->can('reactivate', $deactivated));
        $this->assertFalse($broker->can('deactivate', $superAdmin));
    }

    public function test_super_admin_cannot_deactivate_or_delete_the_last_active_super_admin(): void
    {
        $only = User::factory()->superAdmin()->create();

        $this->assertFalse($only->can('deactivate', $only));
        $this->assertFalse($only->can('delete', $only));

        $second = User::factory()->superAdmin()->create();

        $this->assertTrue($second->can('deactivate', $only));
        $this->assertTrue($only->can('delete', $second));
    }

    public function test_location_admin_cannot_manage_users_at_another_location(): void
    {
        $admin = User::factory()->admin()->create();
        $otherAgent = User::factory()->create();

        $this->assertFalse($admin->can('view', $otherAgent));
        $this->assertFalse($admin->can('update', $otherAgent));
        $this->assertFalse($admin->can('delete', $otherAgent));
    }

    public function test_location_admin_cannot_manage_a_super_admin(): void
    {
        $admin = User::factory()->admin()->create();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->assertFalse($admin->can('view', $superAdmin));
        $this->assertFalse($admin->can('update', $superAdmin));
        $this->assertFalse($admin->can('delete', $superAdmin));
    }

    public function test_agent_cannot_manage_users(): void
    {
        $agent = User::factory()->create();
        $otherAgent = User::factory()->for($agent->location)->create();

        $this->assertFalse($agent->can('viewAny', User::class));
        $this->assertFalse($agent->can('create', User::class));
        $this->assertFalse($agent->can('view', $otherAgent));
        $this->assertFalse($agent->can('update', $otherAgent));
        $this->assertFalse($agent->can('delete', $otherAgent));
        $this->assertFalse($agent->can('deleteAny', User::class));
    }
}
