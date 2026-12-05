<?php

namespace Tests\Feature\Filament;

use App\Enums\LeadActivityType;
use App\Enums\SaleType;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\CreateLead;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\Sale;
use App\Models\SaleStatus;
use App\Models\User;
use App\Support\FreeText;
use Database\Factories\UserFactory;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LeadResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_from_leads(): void
    {
        $this->get(LeadResource::getUrl(isAbsolute: false))->assertRedirect();
    }

    public function test_agent_can_view_leads(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(LeadResource::getUrl(isAbsolute: false))
            ->assertOk();
    }

    public function test_agent_can_create_a_lead(): void
    {
        $agent = User::factory()->create();
        $status = LeadStatus::factory()->create();
        $source = LeadSource::factory()->create();

        Livewire::actingAs($agent)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'ada@example.com',
                'phone' => '555-0100',
                'type' => SaleType::Buyer,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas(Lead::class, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'type' => SaleType::Buyer,
            'lead_status_id' => $status->id,
            'lead_source_id' => $source->id,
            'location_id' => $agent->location_id,
        ]);

        $lead = Lead::query()->where('first_name', 'Ada')->first();

        $this->assertNotNull($lead);
        $this->assertCount(1, $lead->agents);
        $this->assertTrue($lead->agents->contains($agent));
    }

    public function test_agent_can_create_a_lead_with_optional_property_fields(): void
    {
        $agent = User::factory()->create();
        $status = LeadStatus::factory()->create();
        $source = LeadSource::factory()->create();

        Livewire::actingAs($agent)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'type' => SaleType::Seller,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
                'location' => 'Austin',
                'property_type' => 'Single Family',
                'price_range' => '$300k-$500k',
                'bedrooms' => 3,
                'bathrooms' => '2.5',
                'garage' => true,
                'pool' => false,
                'notes' => 'Prefers a quiet street.',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $lead = Lead::query()->where('first_name', 'Ada')->first();

        $this->assertNotNull($lead);
        $this->assertSame(SaleType::Seller, $lead->type);
        $this->assertSame('Austin', $lead->location);
        $this->assertSame($agent->location_id, $lead->location_id);
        $this->assertSame('Single Family', $lead->property_type);
        $this->assertSame('$300k-$500k', $lead->price_range);
        $this->assertSame(3, $lead->bedrooms);
        $this->assertSame('2.5', $lead->bathrooms);
        $this->assertSame(true, $lead->garage);
        $this->assertSame(false, $lead->pool);
        $this->assertSame('Prefers a quiet street.', $lead->notes);
    }

    public function test_agent_can_assign_multiple_agents_when_creating_a_lead(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $listingAgent = User::factory()->for($location)->create();
        $buyersAgent = User::factory()->for($location)->create();
        $status = LeadStatus::factory()->create();
        $source = LeadSource::factory()->create();

        Livewire::actingAs($agent)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'type' => SaleType::Buyer,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
                'agents' => [$listingAgent->id, $buyersAgent->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $lead = Lead::query()->where('first_name', 'Ada')->first();

        $this->assertNotNull($lead);
        $this->assertCount(2, $lead->agents);
        $this->assertTrue($lead->agents->contains($listingAgent));
        $this->assertTrue($lead->agents->contains($buyersAgent));
        $this->assertFalse($lead->agents->contains($agent));
    }

    public function test_lead_requires_a_type(): void
    {
        $agent = User::factory()->create();
        $status = LeadStatus::factory()->create();
        $source = LeadSource::factory()->create();

        Livewire::actingAs($agent)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'type' => null,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
            ])
            ->call('create')
            ->assertHasFormErrors(['type']);

        $this->assertDatabaseMissing(Lead::class, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ]);
    }

    public function test_agent_can_update_assigned_agents_on_a_lead(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $originalAgent = User::factory()->for($location)->create();
        $replacementAgent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($originalAgent);

        Livewire::actingAs($agent)
            ->test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->fillForm([
                'agents' => [$replacementAgent->id],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $lead->refresh()->load('agents');

        $this->assertCount(1, $lead->agents);
        $this->assertTrue($lead->agents->contains($replacementAgent));
        $this->assertFalse($lead->agents->contains($originalAgent));
    }

    public function test_working_tab_shows_contacted_and_qualified_leads_for_the_selected_agent(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $otherAgent = User::factory()->for($location)->create();
        $contacted = $this->assignLead(Lead::factory()->contacted()->recycle($location)->create(), $agent);
        $qualified = $this->assignLead(Lead::factory()->qualified()->recycle($location)->create(), $agent);
        $new = $this->assignLead(Lead::factory()->asNew()->recycle($location)->create(), $agent);
        $lost = $this->assignLead(Lead::factory()->lost()->recycle($location)->create(), $agent);
        $otherContacted = $this->assignLead(Lead::factory()->contacted()->recycle($location)->create(), $otherAgent);

        Livewire::actingAs($agent)
            ->test(ListLeads::class, [
                'activeTab' => 'working',
                'tableFilters' => [
                    'agents' => [
                        'value' => $agent->id,
                    ],
                ],
            ])
            ->assertCanSeeTableRecords([$contacted, $qualified])
            ->assertCanNotSeeTableRecords([$new, $lost, $otherContacted]);
    }

    public function test_stale_tab_shows_working_leads_untouched_for_14_days_for_the_selected_agent(): void
    {
        $this->travelTo('2026-09-14 12:00:00');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $otherAgent = User::factory()->for($location)->create();
        $stale = $this->assignLead(
            Lead::factory()->contacted()->recycle($location)->create([
                'created_at' => now()->subDays(20),
            ]),
            $agent,
        );
        $fresh = $this->assignLead(
            Lead::factory()->contacted()->recycle($location)->create([
                'created_at' => now()->subDays(3),
            ]),
            $agent,
        );
        $touched = $this->assignLead(
            Lead::factory()->qualified()->recycle($location)->create([
                'created_at' => now()->subDays(30),
            ]),
            $agent,
        );
        $lost = $this->assignLead(
            Lead::factory()->lost()->recycle($location)->create([
                'created_at' => now()->subDays(40),
            ]),
            $agent,
        );
        $otherStale = $this->assignLead(
            Lead::factory()->contacted()->recycle($location)->create([
                'created_at' => now()->subDays(25),
            ]),
            $otherAgent,
        );
        LeadActivity::factory()->create([
            'lead_id' => $touched->id,
            'user_id' => $agent->id,
            'type' => LeadActivityType::Call,
            'happened_at' => now()->subDay(),
        ]);

        Livewire::actingAs($agent)
            ->test(ListLeads::class, [
                'activeTab' => 'stale',
                'tableFilters' => [
                    'agents' => [
                        'value' => $agent->id,
                    ],
                ],
            ])
            ->assertCanSeeTableRecords([$stale])
            ->assertCanNotSeeTableRecords([$fresh, $touched, $lost, $otherStale]);
    }

    public function test_lost_tab_shows_lost_leads_for_the_selected_agent(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $otherAgent = User::factory()->for($location)->create();
        $lost = $this->assignLead(Lead::factory()->lost()->recycle($location)->create(), $agent);
        $contacted = $this->assignLead(Lead::factory()->contacted()->recycle($location)->create(), $agent);
        $otherLost = $this->assignLead(Lead::factory()->lost()->recycle($location)->create(), $otherAgent);

        Livewire::actingAs($agent)
            ->test(ListLeads::class, [
                'activeTab' => 'lost',
                'tableFilters' => [
                    'agents' => [
                        'value' => $agent->id,
                    ],
                ],
            ])
            ->assertCanSeeTableRecords([$lost])
            ->assertCanNotSeeTableRecords([$contacted, $otherLost]);
    }

    public function test_closed_tab_shows_leads_with_a_closed_sale_for_the_selected_agent(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $otherAgent = User::factory()->for($location)->create();
        $closed = $this->assignLead(Lead::factory()->qualified()->recycle($location)->create(), $agent);
        $pending = $this->assignLead(Lead::factory()->qualified()->recycle($location)->create(), $agent);
        $otherClosed = $this->assignLead(Lead::factory()->qualified()->recycle($location)->create(), $otherAgent);
        $closedStatus = SaleStatus::factory()->create([
            'name' => 'Closed',
            'slug' => 'closed',
        ]);
        $pendingStatus = SaleStatus::factory()->create([
            'name' => 'Pending',
            'slug' => 'pending',
        ]);
        Sale::factory()->closed()->recycle([$closedStatus, $location])->for($closed)->create();
        Sale::factory()->pending()->recycle([$pendingStatus, $location])->for($pending)->create();
        Sale::factory()->closed()->recycle([$closedStatus, $location])->for($otherClosed)->create();

        Livewire::actingAs($agent)
            ->test(ListLeads::class, [
                'activeTab' => 'closed',
                'tableFilters' => [
                    'agents' => [
                        'value' => $agent->id,
                    ],
                ],
            ])
            ->assertCanSeeTableRecords([$closed])
            ->assertCanNotSeeTableRecords([$pending, $otherClosed])
            ->assertSee('With closed sale');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function officeMemberRoles(): array
    {
        return [
            'agent' => [false],
            'office admin' => [true],
        ];
    }

    #[DataProvider('officeMemberRoles')]
    public function test_office_member_prefills_a_visible_related_lead(bool $isAdmin): void
    {
        $location = Location::factory()->create();
        $member = User::factory()
            ->for($location)
            ->when($isAdmin, fn (UserFactory $factory): UserFactory => $factory->admin())
            ->create();
        $listingAgent = User::factory()->for($location)->create();
        $source = LeadSource::factory()->create();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane@example.com',
            'phone' => '555-0100',
            'type' => SaleType::Seller,
            'lead_source_id' => $source->id,
        ]);
        $lead->agents()->attach([$listingAgent->id]);

        Livewire::actingAs($member)
            ->test(CreateLead::class, ['related' => $lead->id])
            ->assertFormSet([
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'email' => 'jane@example.com',
                'phone' => '555-0100',
                'lead_source_id' => $source->id,
                'type' => SaleType::Buyer,
                'agents' => [$listingAgent->id],
            ]);
    }

    #[DataProvider('officeMemberRoles')]
    public function test_office_member_cannot_prefill_a_lead_from_another_office(bool $isAdmin): void
    {
        $office = Location::factory()->create();
        $otherOffice = Location::factory()->create();
        $member = User::factory()
            ->for($office)
            ->when($isAdmin, fn (UserFactory $factory): UserFactory => $factory->admin())
            ->create();
        $otherAgent = User::factory()->for($otherOffice)->create([
            'name' => 'Hidden Office Agent',
        ]);
        $source = LeadSource::factory()->create();
        $lead = Lead::factory()->recycle($otherOffice)->create([
            'first_name' => 'Nalani',
            'last_name' => 'Voss',
            'email' => 'nalani.voss@example.com',
            'phone' => '555-0199',
            'type' => SaleType::Seller,
            'lead_source_id' => $source->id,
        ]);
        $lead->agents()->attach([$otherAgent->id]);

        Livewire::actingAs($member)
            ->test(CreateLead::class, ['related' => $lead->id])
            ->assertSet('related', $lead->id)
            ->assertFormSet([
                'first_name' => null,
                'last_name' => null,
                'email' => null,
                'phone' => null,
                'lead_source_id' => null,
                'location_id' => null,
                'type' => null,
                'agents' => [$member->id],
            ])
            ->assertDontSee('nalani.voss@example.com')
            ->assertDontSee('555-0199')
            ->assertDontSee('Nalani')
            ->assertDontSee('Voss')
            ->assertDontSee('Hidden Office Agent');
    }

    public function test_agent_cannot_prefill_a_teammates_lead_when_the_office_limits_leads(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $source = LeadSource::factory()->create();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Nalani',
            'last_name' => 'Voss',
            'email' => 'nalani.voss@example.com',
            'phone' => '555-0199',
            'type' => SaleType::Seller,
            'lead_source_id' => $source->id,
        ]);
        $lead->agents()->attach($teammate);

        Livewire::actingAs($agent)
            ->test(CreateLead::class, ['related' => $lead->id])
            ->assertFormSet([
                'first_name' => null,
                'last_name' => null,
                'email' => null,
            ])
            ->assertDontSee('nalani.voss@example.com');
    }

    public function test_unknown_related_lead_opens_a_blank_form(): void
    {
        $agent = User::factory()->create();

        Livewire::actingAs($agent)
            ->test(CreateLead::class, ['related' => 999999])
            ->assertFormSet([
                'first_name' => null,
                'last_name' => null,
                'email' => null,
                'phone' => null,
                'lead_source_id' => null,
                'type' => null,
                'agents' => [$agent->id],
            ]);
    }

    #[DataProvider('officeMemberRoles')]
    public function test_related_lead_prefill_omits_agents_from_another_office(bool $isAdmin): void
    {
        $office = Location::factory()->create();
        $otherOffice = Location::factory()->create();
        $member = User::factory()
            ->for($office)
            ->when($isAdmin, fn (UserFactory $factory): UserFactory => $factory->admin())
            ->create();
        $localAgent = User::factory()->for($office)->create([
            'name' => 'Local Listing Agent',
        ]);
        $otherAgent = User::factory()->for($otherOffice)->create([
            'name' => 'Hidden Office Agent',
        ]);
        $lead = Lead::factory()->recycle($office)->create([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane@example.com',
            'phone' => '555-0100',
            'type' => SaleType::Buyer,
        ]);
        $lead->agents()->attach([$localAgent->id, $otherAgent->id]);

        Livewire::actingAs($member)
            ->test(CreateLead::class, ['related' => $lead->id])
            ->assertFormSet([
                'first_name' => 'Jane',
                'email' => 'jane@example.com',
                'type' => SaleType::Seller,
                'agents' => [$localAgent->id],
            ])
            ->assertDontSee('Hidden Office Agent');
    }

    public function test_super_admin_prefills_a_related_lead_from_another_office(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $admin = User::factory()->superAdmin()->create();
        $westsideAgent = User::factory()->for($westside)->create([
            'name' => 'Wes Agent',
        ]);
        $downtownAgent = User::factory()->for($downtown)->create([
            'name' => 'Dana Agent',
        ]);
        $source = LeadSource::factory()->create();
        $lead = Lead::factory()->recycle($westside)->create([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane@example.com',
            'phone' => '555-0100',
            'type' => SaleType::Seller,
            'lead_source_id' => $source->id,
        ]);
        $lead->agents()->attach([$westsideAgent->id, $downtownAgent->id]);

        Livewire::actingAs($admin)
            ->test(CreateLead::class, ['related' => $lead->id])
            ->assertFormSet([
                'first_name' => 'Jane',
                'last_name' => 'Doe',
                'email' => 'jane@example.com',
                'phone' => '555-0100',
                'lead_source_id' => $source->id,
                'location_id' => $westside->id,
                'type' => SaleType::Buyer,
                'agents' => [$westsideAgent->id],
            ])
            ->assertDontSee('Dana Agent');
    }

    public function test_super_admin_creates_a_lead_without_a_prefilled_agent(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $admin = User::factory()->superAdmin()->create();
        $downtownAgent = User::factory()->for($downtown)->create(['name' => 'Dana Agent']);
        $westsideAgent = User::factory()->for($westside)->create(['name' => 'Wes Agent']);
        $status = LeadStatus::factory()->create();
        $source = LeadSource::factory()->create();

        $component = Livewire::actingAs($admin)
            ->test(CreateLead::class)
            ->assertFormSet([
                'agents' => [],
            ]);

        $openOptions = $this->agentOptionNames($component->instance());

        $this->assertContains('Dana Agent', $openOptions);
        $this->assertContains('Wes Agent', $openOptions);
        $this->assertNotContains($admin->name, $openOptions);

        $component
            ->fillForm([
                'location_id' => $downtown->id,
            ]);

        $downtownOptions = $this->agentOptionNames($component->instance());

        $this->assertSame(['Dana Agent'], array_values($downtownOptions));

        $component
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'type' => SaleType::Buyer,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
                'location_id' => $downtown->id,
                'agents' => [$downtownAgent->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $lead = Lead::query()->where('first_name', 'Ada')->first();

        $this->assertNotNull($lead);
        $this->assertSame($downtown->id, $lead->location_id);
        $this->assertTrue($lead->agents->contains($downtownAgent));
        $this->assertFalse($lead->agents->contains($admin));
        $this->assertFalse($lead->agents->contains($westsideAgent));
    }

    public function test_super_admin_cannot_assign_an_agent_from_another_office(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $admin = User::factory()->superAdmin()->create();
        $westsideAgent = User::factory()->for($westside)->create();
        $status = LeadStatus::factory()->create();
        $source = LeadSource::factory()->create();

        Livewire::actingAs($admin)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'type' => SaleType::Buyer,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
                'location_id' => $downtown->id,
                'agents' => [$westsideAgent->id],
            ])
            ->call('create')
            ->assertHasFormErrors(['agents.0' => 'in']);

        $this->assertDatabaseMissing(Lead::class, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ]);
    }

    public function test_agent_cannot_assign_an_agent_from_another_office(): void
    {
        $agent = User::factory()->create();
        $otherOfficeAgent = User::factory()->create();
        $status = LeadStatus::factory()->create();
        $source = LeadSource::factory()->create();

        Livewire::actingAs($agent)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'type' => SaleType::Buyer,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
                'agents' => [$otherOfficeAgent->id],
            ])
            ->call('create')
            ->assertHasFormErrors(['agents.0' => 'in']);

        $this->assertDatabaseMissing(Lead::class, [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ]);
    }

    public function test_lead_notes_accept_two_thousand_characters(): void
    {
        $agent = User::factory()->create();
        $lead = Lead::factory()->recycle($agent->location)->create([
            'notes' => 'Short note.',
        ]);
        $notes = str_repeat('a', 2000);

        Livewire::actingAs($agent)
            ->test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->fillForm([
                'notes' => $notes,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($notes, $lead->fresh()->notes);
    }

    public function test_lead_notes_reject_text_past_the_maximum_length(): void
    {
        $agent = User::factory()->create();
        $lead = Lead::factory()->recycle($agent->location)->create([
            'notes' => 'Short note.',
        ]);

        Livewire::actingAs($agent)
            ->test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->fillForm([
                'notes' => str_repeat('a', FreeText::MAX_LENGTH + 1),
            ])
            ->call('save')
            ->assertHasFormErrors(['notes' => 'max']);

        $this->assertSame('Short note.', $lead->fresh()->notes);
    }

    public function test_agent_cannot_delete_a_lead_from_the_edit_page(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();

        Livewire::actingAs($agent)
            ->test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->assertActionHidden('delete')
            ->mountAction('delete')
            ->call('callMountedAction');

        $this->assertModelExists($lead);
    }

    public function test_agent_cannot_bulk_delete_leads(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $first = Lead::factory()->recycle($location)->create();
        $second = Lead::factory()->recycle($location)->create();

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->assertTableBulkActionHidden('delete')
            ->mountTableBulkAction('delete', [$first, $second])
            ->call('callMountedAction');

        $this->assertModelExists($first);
        $this->assertModelExists($second);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function deletingAdministrators(): array
    {
        return [
            'office admin' => ['admin'],
            'super admin' => ['superAdmin'],
        ];
    }

    #[DataProvider('deletingAdministrators')]
    public function test_administrator_can_delete_a_lead(string $state): void
    {
        $admin = $this->administrator($state);
        $lead = Lead::factory()->recycle($this->locationFor($admin))->create();

        Livewire::actingAs($admin)
            ->test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->callAction('delete');

        $this->assertModelMissing($lead);
    }

    #[DataProvider('deletingAdministrators')]
    public function test_administrator_can_bulk_delete_leads(string $state): void
    {
        $admin = $this->administrator($state);
        $location = $this->locationFor($admin);
        $first = Lead::factory()->recycle($location)->create();
        $second = Lead::factory()->recycle($location)->create();

        Livewire::actingAs($admin)
            ->test(ListLeads::class)
            ->callTableBulkAction('delete', [$first, $second]);

        $this->assertModelMissing($first);
        $this->assertModelMissing($second);
    }

    public function test_edit_page_links_to_create_related_lead(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();

        Livewire::actingAs($agent)
            ->test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->assertActionExists('createRelatedLead');
    }

    private function administrator(string $state): User
    {
        $factory = User::factory();

        return match ($state) {
            'admin' => $factory->admin()->create(),
            'superAdmin' => $factory->superAdmin()->create(),
        };
    }

    private function locationFor(User $user): Location
    {
        return $user->location ?? Location::factory()->create();
    }

    private function assignLead(Lead $lead, User $agent): Lead
    {
        $lead->agents()->attach($agent);

        return $lead;
    }

    /**
     * @return list<string>
     */
    private function agentOptionNames(CreateLead $page): array
    {
        $agents = $page->getSchema('form')?->getComponent('agents');

        $this->assertInstanceOf(Select::class, $agents);

        return array_values($agents->getOptionsFromRelationship() ?? []);
    }
}
