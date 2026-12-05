<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Analytics;
use App\Filament\Pages\EditProfile;
use App\Filament\Pages\Today;
use App\Filament\Resources\IntakeEndpoints\IntakeEndpointResource;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Schemas\LeadForm;
use App\Filament\Resources\LeadStatuses\Pages\ManageLeadStatuses;
use App\Filament\Resources\Locations\Pages\ManageLocations;
use App\Filament\Widgets\LeadsStatsOverview;
use App\Filament\Widgets\SalesStatsOverview;
use App\Models\IntakeEndpoint;
use App\Models\Lead;
use App\Models\Location;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Pages\Dashboard;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BrokerAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_broker_login_lands_on_the_personal_dashboard(): void
    {
        $broker = User::factory()->broker()->create();
        $lead = Lead::factory()->create(['first_name' => 'Helen']);
        $lead->agents()->attach($broker);

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $broker->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertRedirect(Dashboard::getUrl());

        $this->actingAs($broker)
            ->get(Dashboard::getUrl(isAbsolute: false))
            ->assertOk()
            ->assertSeeLivewire(SalesStatsOverview::class)
            ->assertSeeLivewire(LeadsStatsOverview::class)
            ->assertSee('Helen');

        $this->actingAs($broker)
            ->get(Analytics::getUrl(isAbsolute: false))
            ->assertOk();

        $this->actingAs($broker)
            ->get(Today::getUrl(isAbsolute: false))
            ->assertOk();
    }

    public function test_broker_can_edit_a_lead_and_be_assigned_in_any_office(): void
    {
        $office = Location::factory()->create();
        $broker = User::factory()->broker()->create(['name' => 'Riley Broker']);
        $superAdmin = User::factory()->superAdmin()->create();
        $agent = User::factory()->for($office)->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create(['first_name' => 'Visible']);

        $this->actingAs($manager);
        $assignable = LeadForm::assignableAgentIds($office->id, [
            $broker->id,
            $superAdmin->id,
            $agent->id,
        ]);

        $this->assertEqualsCanonicalizing([$broker->id, $agent->id], $assignable);

        $this->actingAs($broker)
            ->get(LeadResource::getUrl('edit', ['record' => $lead], isAbsolute: false))
            ->assertOk();

        $this->assertTrue($broker->can('update', $lead));
        $this->assertFalse($superAdmin->leads()->whereKey($lead->id)->exists());
    }

    public function test_broker_can_edit_lookups_locations_and_intake_secrets(): void
    {
        $broker = User::factory()->broker()->create();
        $endpoint = IntakeEndpoint::factory()->create();
        $location = Location::factory()->create();

        Livewire::actingAs($broker)
            ->test(ManageLeadStatuses::class)
            ->assertActionVisible('create');

        Livewire::actingAs($broker)
            ->test(ManageLocations::class)
            ->assertActionVisible('create')
            ->assertTableActionVisible('edit', $location);

        $this->actingAs($broker)
            ->get(IntakeEndpointResource::getUrl('edit', ['record' => $endpoint], isAbsolute: false))
            ->assertOk()
            ->assertSee('Rotate secret');
    }

    public function test_broker_can_edit_their_own_profile_and_cannot_change_their_role_from_it(): void
    {
        $broker = User::factory()->broker()->create([
            'receives_task_reminder_emails' => false,
        ]);

        Livewire::actingAs($broker)
            ->test(EditProfile::class)
            ->fillForm([
                'receives_task_reminder_emails' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $broker->refresh();

        $this->assertTrue($broker->receives_task_reminder_emails);
        $this->assertTrue($broker->isBroker());
        $this->assertNull($broker->location_id);
    }
}
