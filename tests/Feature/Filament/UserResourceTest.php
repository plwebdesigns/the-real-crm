<?php

namespace Tests\Feature\Filament;

use App\Enums\UserRole;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UserResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_from_agents(): void
    {
        $this->get(UserResource::getUrl(isAbsolute: false))->assertRedirect();
    }

    public function test_admin_can_view_agents(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(UserResource::getUrl(isAbsolute: false))
            ->assertOk();
    }

    public function test_agent_cannot_view_agents_resource(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(UserResource::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_admin_can_create_an_agent_at_their_location(): void
    {
        $admin = User::factory()->admin()->create();

        Livewire::actingAs($admin)
            ->test(CreateUser::class)
            ->fillForm([
                'name' => 'Jordan Agent',
                'email' => 'jordan@example.com',
                'role' => UserRole::Agent->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas(User::class, [
            'name' => 'Jordan Agent',
            'email' => 'jordan@example.com',
            'role' => UserRole::Agent->value,
            'location_id' => $admin->location_id,
        ]);
    }

    public function test_office_manager_cannot_create_a_broker_or_super_admin(): void
    {
        $admin = User::factory()->officeManager()->create();

        Livewire::actingAs($admin)
            ->test(CreateUser::class)
            ->fillForm([
                'name' => 'Escalated Admin',
                'email' => 'escalated@example.com',
                'role' => UserRole::Broker->value,
            ])
            ->call('create')
            ->assertHasFormErrors(['role']);

        $this->assertDatabaseMissing(User::class, [
            'email' => 'escalated@example.com',
        ]);

        $forced = invade(Livewire::actingAs($admin)->test(CreateUser::class)->instance())
            ->constrainUserLocationFields([
                'role' => UserRole::SuperAdmin->value,
                'location_id' => null,
            ]);

        $this->assertSame(UserRole::Agent->value, $forced['role']);
        $this->assertSame($admin->location_id, $forced['location_id']);
    }

    public function test_super_admin_can_create_a_broker_without_an_office(): void
    {
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(CreateUser::class)
            ->fillForm([
                'name' => 'Riley Broker',
                'email' => 'riley@example.com',
                'role' => UserRole::Broker->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas(User::class, [
            'email' => 'riley@example.com',
            'role' => UserRole::Broker->value,
            'location_id' => null,
        ]);
    }

    public function test_office_manager_deactivates_and_reactivates_an_agent(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->officeManager()->for($location)->create();
        $agent = User::factory()->for($location)->create();

        Livewire::actingAs($admin)
            ->test(EditUser::class, ['record' => $agent->getRouteKey()])
            ->assertActionVisible('deactivate')
            ->callAction('deactivate');

        $this->assertNotNull($agent->fresh()->deactivated_at);

        Livewire::actingAs($admin)
            ->test(ListUsers::class)
            ->callTableAction('reactivate', $agent);

        $this->assertNull($agent->fresh()->deactivated_at);
    }

    public function test_location_admin_does_not_see_agents_from_another_location(): void
    {
        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $admin = User::factory()->admin()->for($miami)->create();
        $localAgent = User::factory()->for($miami)->create();
        $otherAgent = User::factory()->for($boston)->create();

        Livewire::actingAs($admin)
            ->test(ListUsers::class)
            ->assertCanSeeTableRecords([$admin, $localAgent])
            ->assertCanNotSeeTableRecords([$otherAgent]);
    }
}
