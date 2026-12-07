<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Leads\Pages\LeadBoard;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\SavedList;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SavedLeadListTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_agent_saves_a_personal_list_and_reopens_those_filters(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $boston = Location::factory()->create(['name' => 'Boston']);
        $agent = User::factory()->for($downtown)->create();
        $qualified = LeadStatus::factory()->create(['name' => 'Qualified', 'slug' => 'qualified']);
        $fresh = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $match = Lead::factory()->recycle($downtown)->create([
            'first_name' => 'Ada',
            'lead_status_id' => $qualified->id,
        ]);
        $otherStatus = Lead::factory()->recycle($downtown)->create([
            'lead_status_id' => $fresh->id,
        ]);
        $otherOffice = Lead::factory()->recycle($boston)->create([
            'lead_status_id' => $qualified->id,
        ]);

        $component = Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->filterTable('lead_status_id', $qualified->id)
            ->callAction('saveSavedList', [
                'name' => 'Qualified downtown',
                'is_shared' => true,
            ])
            ->assertHasNoActionErrors();

        $list = SavedList::query()->first();
        $this->assertNotNull($list);
        $this->assertFalse($list->is_shared);
        $this->assertNull($list->location_id);

        $component
            ->assertHasNoActionErrors()
            ->assertNotified('Saved list "Qualified downtown".');

        $list = SavedList::query()->first();
        $this->assertNotNull($list);
        $this->assertFalse($list->is_shared);
        $this->assertNull($list->location_id);
        $this->assertSame($agent->id, $list->user_id);

        $component
            ->resetTableFilters()
            ->assertCanSeeTableRecords([$match, $otherStatus])
            ->assertCanNotSeeTableRecords([$otherOffice])
            ->callAction('openSavedList', [
                'saved_list_id' => $list->id,
            ])
            ->assertNotified('Opened "Qualified downtown".')
            ->assertCanSeeTableRecords([$match])
            ->assertCanNotSeeTableRecords([$otherStatus, $otherOffice]);
    }

    public function test_a_personal_list_stays_hidden_from_another_user(): void
    {
        $location = Location::factory()->create();
        $owner = User::factory()->for($location)->create();
        $other = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $list = SavedList::factory()->for($owner)->create([
            'name' => 'Morning calls',
            'payload' => [
                'filters' => [],
                'tab' => 'lost',
                'search' => null,
                'sort' => null,
            ],
        ]);

        Livewire::actingAs($other)
            ->test(ListLeads::class)
            ->callAction('openSavedList', [
                'saved_list_id' => $list->id,
            ])
            ->assertHasActionErrors(['saved_list_id' => 'The selected list is invalid.'])
            ->assertSet('activeTab', 'all');

        $this->assertTrue($other->can('view', $lead));
        $this->assertFalse($other->can('view', $list));
        $this->assertTrue(SavedList::query()->whereKey($list->id)->exists());
    }

    public function test_a_shared_list_is_visible_in_that_office_and_does_not_widen_leads(): void
    {
        $downtown = Location::factory()->agentsSeeOwnLeadsOnly()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $agent = User::factory()->for($downtown)->create();
        $teammate = User::factory()->for($downtown)->create();
        $westsideManager = User::factory()->officeManager()->for($westside)->create();
        $mine = Lead::factory()->recycle($downtown)->create(['first_name' => 'Mine']);
        $mine->agents()->attach($agent);
        $theirs = Lead::factory()->recycle($downtown)->create(['first_name' => 'Theirs']);
        $theirs->agents()->attach($teammate);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callAction('saveSavedList', [
                'name' => 'Office pipeline',
                'is_shared' => true,
                'location_id' => $westside->id,
            ])
            ->assertHasNoActionErrors();

        $list = SavedList::query()->where('name', 'Office pipeline')->first();
        $this->assertNotNull($list);
        $this->assertTrue($list->is_shared);
        $this->assertSame($downtown->id, $list->location_id);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callAction('openSavedList', [
                'saved_list_id' => $list->id,
            ])
            ->assertHasNoActionErrors()
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs]);

        Livewire::actingAs($westsideManager)
            ->test(ListLeads::class)
            ->callAction('openSavedList', [
                'saved_list_id' => $list->id,
            ])
            ->assertHasActionErrors(['saved_list_id' => 'The selected list is invalid.']);

        $this->assertTrue($agent->can('view', $list));
        $this->assertFalse($westsideManager->can('view', $list));
        $this->assertFalse($agent->can('delete', $list));
    }

    public function test_broker_shares_a_list_with_a_chosen_office_and_that_pin_filters_leads(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $broker = User::factory()->broker()->create();
        $downtownLead = Lead::factory()->recycle($downtown)->create(['first_name' => 'Downtown']);
        $westsideLead = Lead::factory()->recycle($westside)->create(['first_name' => 'Westside']);

        Livewire::actingAs($broker)
            ->test(ListLeads::class)
            ->callAction('saveSavedList', [
                'name' => 'Downtown only',
                'is_shared' => true,
            ])
            ->assertHasActionErrors(['location_id']);

        Livewire::actingAs($broker)
            ->test(ListLeads::class)
            ->filterTable('location_id', $downtown->id)
            ->callAction('saveSavedList', [
                'name' => 'Downtown only',
                'is_shared' => true,
                'location_id' => $downtown->id,
            ])
            ->assertHasNoActionErrors()
            ->resetTableFilters()
            ->assertCanSeeTableRecords([$downtownLead, $westsideLead])
            ->callAction('openSavedList', [
                'saved_list_id' => SavedList::query()->where('name', 'Downtown only')->value('id'),
            ])
            ->assertCanSeeTableRecords([$downtownLead])
            ->assertCanNotSeeTableRecords([$westsideLead]);

        $list = SavedList::query()->where('name', 'Downtown only')->first();
        $this->assertNotNull($list);
        $this->assertSame($downtown->id, $list->location_id);
        $this->assertTrue($broker->can('view', $list));
    }

    public function test_duplicate_personal_names_are_rejected_and_deleting_a_list_keeps_the_leads(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $colleague = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();

        $component = Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callAction('saveSavedList', [
                'name' => 'My calls',
            ])
            ->assertHasNoActionErrors();

        $component
            ->callAction('saveSavedList', [
                'name' => 'My calls',
            ])
            ->assertHasActionErrors(['name' => 'You already have a list with this name.']);

        $list = SavedList::query()->where('name', 'My calls')->firstOrFail();

        Livewire::actingAs($colleague)
            ->test(ListLeads::class)
            ->assertActionHidden('deleteSavedList');

        $this->assertModelExists($list);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callAction('deleteSavedList', [
                'saved_list_id' => $list->id,
            ])
            ->assertNotified('Deleted saved list "My calls".');

        $this->assertModelMissing($list);
        $this->assertModelExists($lead);
    }

    public function test_opening_a_list_ignores_an_unknown_filter_sort_and_tab(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $status = LeadStatus::factory()->create();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
            'lead_status_id' => $status->id,
        ]);
        $list = SavedList::factory()->for($manager)->create([
            'name' => 'Injected',
            'payload' => [
                'filters' => [
                    'not_a_filter' => ['value' => '1); drop table leads;--'],
                    'lead_status_id' => ['value' => $status->id],
                ],
                'tab' => 'working; drop table leads',
                'search' => 'Ada',
                'sort' => '(select 1 from leads):asc',
            ],
        ]);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callAction('openSavedList', [
                'saved_list_id' => $list->id,
            ])
            ->assertHasNoActionErrors()
            ->assertSet('activeTab', null)
            ->assertSet('tableSort', null)
            ->assertSet('tableSearch', 'Ada')
            ->assertCanSeeTableRecords([$lead]);

        $this->assertSame(1, Lead::query()->count());
    }

    public function test_lead_list_keeps_filters_in_the_session_and_the_board_does_not(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $qualified = LeadStatus::factory()->create(['name' => 'Qualified', 'slug' => 'qualified']);
        $fresh = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $match = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
            'lead_status_id' => $qualified->id,
        ]);
        $other = Lead::factory()->recycle($location)->create([
            'lead_status_id' => $fresh->id,
        ]);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->filterTable('lead_status_id', $qualified->id)
            ->searchTable('Ada')
            ->sortTable('first_name', 'asc');

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->assertCanSeeTableRecords([$match])
            ->assertCanNotSeeTableRecords([$other])
            ->assertSet('tableSearch', 'Ada')
            ->assertSet('tableSort', 'first_name:asc');

        $this->assertFalse((new LeadBoard)->persistsFiltersInSession());
    }

    public function test_two_offices_can_share_lists_with_the_same_name(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $downtownManager = User::factory()->officeManager()->for($downtown)->create();
        $westsideManager = User::factory()->officeManager()->for($westside)->create();

        Livewire::actingAs($downtownManager)
            ->test(ListLeads::class)
            ->callAction('saveSavedList', [
                'name' => 'Hot',
                'is_shared' => true,
            ])
            ->assertHasNoActionErrors();

        Livewire::actingAs($westsideManager)
            ->test(ListLeads::class)
            ->callAction('saveSavedList', [
                'name' => 'Hot',
                'is_shared' => true,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(2, SavedList::query()->where('name', 'Hot')->where('is_shared', true)->count());
    }

    public function test_a_manager_can_delete_a_shared_list_in_their_office(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $owner = User::factory()->officeManager()->for($downtown)->create();
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $outsider = User::factory()->officeManager()->for($westside)->create();
        $lead = Lead::factory()->recycle($downtown)->create();
        $list = SavedList::factory()->for($owner)->shared()->create([
            'location_id' => $downtown->id,
            'name' => 'Shared pipeline',
        ]);

        Livewire::actingAs($outsider)
            ->test(ListLeads::class)
            ->assertActionHidden('deleteSavedList');

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callAction('deleteSavedList', [
                'saved_list_id' => $list->id,
            ])
            ->assertNotified('Deleted saved list "Shared pipeline".');

        $this->assertModelMissing($list);
        $this->assertModelExists($lead);
    }

    public function test_saved_list_name_and_payload_are_limited(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $status = LeadStatus::factory()->create();

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callAction('saveSavedList', [
                'name' => str_repeat('a', 101),
            ])
            ->assertHasActionErrors(['name']);

        $this->assertSame(0, SavedList::query()->count());

        $longSearch = str_repeat('b', 300);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->set('tableSearch', $longSearch)
            ->set('tableFilters', [
                'lead_status_id' => ['value' => $status->id],
                'not_a_filter' => ['value' => 'drop me'],
            ])
            ->callAction('saveSavedList', [
                'name' => 'Bounded',
            ])
            ->assertHasNoActionErrors();

        $payload = SavedList::query()->firstOrFail()->payload;

        $this->assertSame(SavedList::MaxSearchLength, strlen($payload['search']));
        $this->assertArrayHasKey('lead_status_id', $payload['filters']);
        $this->assertArrayNotHasKey('not_a_filter', $payload['filters']);
        $this->assertNull(SavedList::sanitizePayload([
            'filters' => ['lead_status_id' => ['value' => str_repeat('c', 9000)]],
            'tab' => null,
            'search' => '',
            'sort' => null,
        ], ['lead_status_id'], ['all'], ['first_name']));
    }

    public function test_a_duplicate_name_race_is_reported_as_a_validation_error(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $raced = false;

        SavedList::creating(function (SavedList $list) use (&$raced): void {
            if ($raced || $list->name !== 'Race') {
                return;
            }

            $raced = true;

            SavedList::withoutEvents(function () use ($list): void {
                $duplicate = new SavedList;
                $duplicate->forceFill([
                    'user_id' => $list->user_id,
                    'location_id' => null,
                    'resource' => SavedList::ResourceLeads,
                    'name' => $list->name,
                    'name_scope' => SavedList::nameScopeFor(false, (int) $list->user_id, null),
                    'is_shared' => false,
                    'payload' => [
                        'filters' => [],
                        'tab' => null,
                        'search' => '',
                        'sort' => null,
                    ],
                ])->save();
            });
        });

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callAction('saveSavedList', [
                'name' => 'Race',
            ])
            ->assertHasActionErrors(['name' => 'You already have a list with this name.']);

        $this->assertSame(1, SavedList::query()->count());
    }
}
