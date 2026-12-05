<?php

namespace Tests\Feature;

use App\Models\IntakeEndpoint;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class IntakeEndpointPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_office_admin_can_manage_endpoints_at_their_office(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $endpoint = IntakeEndpoint::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertTrue($admin->can('viewAny', IntakeEndpoint::class));
        $this->assertTrue($admin->can('create', IntakeEndpoint::class));
        $this->assertTrue($admin->can('view', $endpoint));
        $this->assertTrue($admin->can('update', $endpoint));
        $this->assertTrue($admin->can('delete', $endpoint));
        $this->assertTrue($admin->can('deleteAny', IntakeEndpoint::class));
    }

    public function test_office_admin_cannot_manage_another_offices_endpoint(): void
    {
        $admin = User::factory()->admin()->create();
        $endpoint = IntakeEndpoint::factory()->create();

        $this->assertFalse($admin->can('view', $endpoint));
        $this->assertFalse($admin->can('update', $endpoint));
        $this->assertFalse($admin->can('delete', $endpoint));
    }

    public function test_super_admin_can_manage_endpoints_at_any_office(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $endpoint = IntakeEndpoint::factory()->create();

        $this->assertTrue($admin->can('viewAny', IntakeEndpoint::class));
        $this->assertTrue($admin->can('create', IntakeEndpoint::class));
        $this->assertTrue($admin->can('view', $endpoint));
        $this->assertTrue($admin->can('update', $endpoint));
        $this->assertTrue($admin->can('delete', $endpoint));
    }

    public function test_agent_cannot_manage_endpoints(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $endpoint = IntakeEndpoint::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->assertFalse($agent->can('viewAny', IntakeEndpoint::class));
        $this->assertFalse($agent->can('create', IntakeEndpoint::class));
        $this->assertFalse($agent->can('view', $endpoint));
        $this->assertFalse($agent->can('update', $endpoint));
        $this->assertFalse($agent->can('delete', $endpoint));
        $this->assertFalse($agent->can('deleteAny', IntakeEndpoint::class));
    }

    public function test_broker_can_view_an_endpoint_and_cannot_change_it(): void
    {
        $broker = User::factory()->broker()->create();
        $endpoint = IntakeEndpoint::factory()->create();

        $this->assertTrue($broker->can('viewAny', IntakeEndpoint::class));
        $this->assertTrue($broker->can('view', $endpoint));
        $this->assertFalse($broker->can('create', IntakeEndpoint::class));
        $this->assertFalse($broker->can('update', $endpoint));
        $this->assertFalse($broker->can('delete', $endpoint));
        $this->assertFalse($broker->can('deleteAny', IntakeEndpoint::class));
    }
}
