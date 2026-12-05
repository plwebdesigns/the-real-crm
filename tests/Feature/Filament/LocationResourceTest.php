<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Locations\LocationResource;
use App\Filament\Resources\Locations\Pages\ManageLocations;
use App\Models\Lead;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LocationResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_from_locations(): void
    {
        $this->get(LocationResource::getUrl(isAbsolute: false))->assertRedirect();
    }

    public function test_super_admin_can_view_locations(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->get(LocationResource::getUrl(isAbsolute: false))
            ->assertOk();
    }

    public function test_location_admin_cannot_view_locations(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(LocationResource::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_agent_cannot_view_locations(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(LocationResource::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_super_admin_can_create_a_location(): void
    {
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(ManageLocations::class)
            ->callAction('create', [
                'name' => 'Miami Beach',
            ]);

        $this->assertDatabaseHas(Location::class, [
            'name' => 'Miami Beach',
        ]);
    }

    public function test_super_admin_can_save_a_mailing_address(): void
    {
        $office = Location::factory()->create(['name' => 'Downtown', 'address' => null]);
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(ManageLocations::class)
            ->callTableAction('edit', $office, data: [
                'name' => 'Downtown',
                'address' => '100 Main St, Miami, FL',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('100 Main St, Miami, FL', $office->fresh()->address);
    }

    public function test_super_admin_cannot_delete_a_location_assigned_to_a_user(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $location = Location::factory()->create();
        User::factory()->for($location)->create();

        Livewire::actingAs($admin)
            ->test(ManageLocations::class)
            ->callTableAction('delete', $location)
            ->assertNotified("Can't delete: used by 1 user");

        $this->assertModelExists($location);
    }

    public function test_super_admin_cannot_delete_a_location_assigned_to_a_lead(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $location = Location::factory()->create();
        Lead::factory()->recycle($location)->create();

        Livewire::actingAs($admin)
            ->test(ManageLocations::class)
            ->callTableAction('delete', $location)
            ->assertNotified("Can't delete: used by 1 lead");

        $this->assertModelExists($location);
    }

    public function test_super_admin_can_delete_an_unused_location(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $location = Location::factory()->create();

        Livewire::actingAs($admin)
            ->test(ManageLocations::class)
            ->callTableAction('delete', $location);

        $this->assertModelMissing($location);
    }

    public function test_bulk_delete_stops_when_a_selected_location_is_in_use(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $used = Location::factory()->create();
        $unused = Location::factory()->create();
        User::factory()->for($used)->count(2)->create();

        Livewire::actingAs($admin)
            ->test(ManageLocations::class)
            ->callTableBulkAction('delete', [$used, $unused])
            ->assertNotified("Can't delete: used by 2 users");

        $this->assertModelExists($used);
        $this->assertModelExists($unused);
    }
}
