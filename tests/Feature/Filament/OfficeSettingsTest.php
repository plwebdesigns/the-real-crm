<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\OfficeSettings;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Locations\Pages\ManageLocations;
use App\Models\Lead;
use App\Models\Location;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OfficeSettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_from_office_settings(): void
    {
        $this->get(OfficeSettings::getUrl(isAbsolute: false))->assertRedirect();
    }

    public function test_agent_cannot_open_office_settings(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(OfficeSettings::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_office_manager_toggles_only_their_office(): void
    {
        $office = Location::factory()->create(['name' => 'Downtown', 'agents_see_own_leads_only' => false]);
        $other = Location::factory()->create(['name' => 'Westside', 'agents_see_own_leads_only' => false]);
        $manager = User::factory()->officeManager()->for($office)->create();

        Livewire::actingAs($manager)
            ->test(OfficeSettings::class)
            ->assertFormSet([
                'agents_see_own_leads_only' => false,
            ])
            ->fillForm([
                'agents_see_own_leads_only' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Office settings saved');

        $this->assertTrue($office->fresh()->agents_see_own_leads_only);
        $this->assertFalse($other->fresh()->agents_see_own_leads_only);
    }

    public function test_broker_toggles_any_office(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown', 'agents_see_own_leads_only' => true]);
        $westside = Location::factory()->create(['name' => 'Westside', 'agents_see_own_leads_only' => false]);
        $broker = User::factory()->broker()->create();

        Livewire::actingAs($broker)
            ->test(OfficeSettings::class)
            ->fillForm([
                'location_id' => $westside->id,
            ])
            ->assertFormSet([
                'agents_see_own_leads_only' => false,
            ])
            ->fillForm([
                'agents_see_own_leads_only' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($westside->fresh()->agents_see_own_leads_only);
        $this->assertTrue($downtown->fresh()->agents_see_own_leads_only);
    }

    public function test_super_admin_can_set_the_flag_on_the_location_form(): void
    {
        $office = Location::factory()->create(['name' => 'Downtown', 'agents_see_own_leads_only' => false]);
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(ManageLocations::class)
            ->callTableAction('edit', $office, data: [
                'name' => 'Downtown',
                'agents_see_own_leads_only' => true,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertTrue($office->fresh()->agents_see_own_leads_only);
    }

    public function test_office_manager_can_save_the_mailing_address(): void
    {
        $office = Location::factory()->create(['address' => null]);
        $manager = User::factory()->officeManager()->for($office)->create();

        Livewire::actingAs($manager)
            ->test(OfficeSettings::class)
            ->fillForm([
                'address' => "100 Main St\nMiami, FL 33101",
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame("100 Main St\nMiami, FL 33101", $office->fresh()->address);
    }

    public function test_global_search_hides_a_teammates_lead_when_the_office_limits_leads(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $mine = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
            'last_name' => 'Minelead',
        ]);
        $mine->agents()->attach($agent);
        $theirs = Lead::factory()->recycle($location)->create([
            'first_name' => 'Bea',
            'last_name' => 'Theirlead',
        ]);
        $theirs->agents()->attach($teammate);

        $this->actingAs($agent);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $titles = LeadResource::getGlobalSearchResults('lead')
            ->map(fn (GlobalSearchResult $result): string => $result->title)
            ->all();

        $this->assertContains('Ada Minelead', $titles);
        $this->assertNotContains('Bea Theirlead', $titles);
    }

    public function test_global_search_includes_a_teammates_lead_when_the_office_shares_leads(): void
    {
        $location = Location::factory()->create(['agents_see_own_leads_only' => false]);
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $theirs = Lead::factory()->recycle($location)->create([
            'first_name' => 'Bea',
            'last_name' => 'Sharedlead',
        ]);
        $theirs->agents()->attach($teammate);

        $this->actingAs($agent);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $titles = LeadResource::getGlobalSearchResults('Sharedlead')
            ->map(fn (GlobalSearchResult $result): string => $result->title)
            ->all();

        $this->assertContains('Bea Sharedlead', $titles);
    }
}
