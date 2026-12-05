<?php

namespace Tests\Feature\Filament;

use App\Enums\SaleType;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\LeadBoard;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LeadBoardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_from_the_lead_board(): void
    {
        $this->get(LeadResource::getUrl('board', isAbsolute: false))
            ->assertRedirect();
    }

    public function test_agent_can_view_the_lead_board(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(LeadResource::getUrl('board', isAbsolute: false))
            ->assertOk();
    }

    public function test_board_renders_horizontal_column_markup(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        LeadStatus::factory()->create(['name' => 'Contacted', 'slug' => 'contacted']);

        Livewire::actingAs($agent)
            ->test(LeadBoard::class)
            ->assertSeeHtml([
                'class="lead-board"',
                'class="lead-board-column"',
                'class="lead-board-column-body"',
                'display: flex',
                'flex: 0 0 18rem',
            ]);
    }

    public function test_list_view_links_to_the_board(): void
    {
        $agent = User::factory()->create();

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->assertActionExists('board');
    }

    public function test_board_groups_office_leads_under_pipeline_statuses(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $new = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $contacted = LeadStatus::factory()->create(['name' => 'Contacted', 'slug' => 'contacted']);
        $qualified = LeadStatus::factory()->create(['name' => 'Qualified', 'slug' => 'qualified']);
        $lost = LeadStatus::factory()->create(['name' => 'Lost', 'slug' => 'lost']);
        $converted = LeadStatus::factory()->create(['name' => 'Converted', 'slug' => 'converted']);

        $newLead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Nora',
            'last_name' => 'New',
            'lead_status_id' => $new->id,
        ]);
        $contactedLead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Casey',
            'last_name' => 'Contacted',
            'lead_status_id' => $contacted->id,
        ]);
        $qualifiedLead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Quinn',
            'last_name' => 'Qualified',
            'lead_status_id' => $qualified->id,
        ]);
        $lostLead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Lana',
            'last_name' => 'Lost',
            'lead_status_id' => $lost->id,
        ]);
        $convertedLead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Cody',
            'last_name' => 'Converted',
            'lead_status_id' => $converted->id,
        ]);

        Livewire::actingAs($agent)
            ->test(LeadBoard::class)
            ->assertSeeHtmlInOrder(['New', 'Contacted', 'Qualified', 'Lost', 'Converted'])
            ->assertSee([
                'Nora New',
                'Casey Contacted',
                'Quinn Qualified',
                'Lana Lost',
                'Cody Converted',
            ])
            ->assertSeeHtml([
                'data-lead-id="'.$newLead->id.'"',
                'data-lead-id="'.$contactedLead->id.'"',
                'data-lead-id="'.$qualifiedLead->id.'"',
                'data-lead-id="'.$lostLead->id.'"',
                'data-lead-id="'.$convertedLead->id.'"',
            ]);
    }

    public function test_agent_can_move_a_lead_to_another_status(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $new = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $contacted = LeadStatus::factory()->create(['name' => 'Contacted', 'slug' => 'contacted']);
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'lead_status_id' => $new->id,
        ]);

        Livewire::actingAs($agent)
            ->test(LeadBoard::class)
            ->call('moveLead', $lead->id, $contacted->id)
            ->assertHasNoErrors()
            ->assertNotified();

        $this->assertSame($contacted->id, $lead->fresh()->lead_status_id);
    }

    public function test_agent_does_not_see_another_offices_leads_on_the_board(): void
    {
        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $agent = User::factory()->for($miami)->create();
        $status = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $localLead = Lead::factory()->recycle($miami)->create([
            'first_name' => 'Local',
            'last_name' => 'Lead',
            'lead_status_id' => $status->id,
        ]);
        $otherLead = Lead::factory()->recycle($boston)->create([
            'first_name' => 'Other',
            'last_name' => 'Office',
            'lead_status_id' => $status->id,
        ]);

        Livewire::actingAs($agent)
            ->test(LeadBoard::class)
            ->assertSee('Local Lead')
            ->assertDontSee('Other Office')
            ->assertSeeHtml('data-lead-id="'.$localLead->id.'"')
            ->assertDontSeeHtml('data-lead-id="'.$otherLead->id.'"');
    }

    public function test_agent_does_not_see_a_teammates_lead_on_the_board_when_the_office_limits_leads(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $status = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $contacted = LeadStatus::factory()->create(['name' => 'Contacted', 'slug' => 'contacted']);
        $mine = Lead::factory()->recycle($location)->create([
            'first_name' => 'Local',
            'last_name' => 'Lead',
            'lead_status_id' => $status->id,
        ]);
        $mine->agents()->attach($agent);
        $theirs = Lead::factory()->recycle($location)->create([
            'first_name' => 'Hidden',
            'last_name' => 'Teammate',
            'lead_status_id' => $status->id,
        ]);
        $theirs->agents()->attach($teammate);

        Livewire::actingAs($agent)
            ->test(LeadBoard::class)
            ->assertSee('Local Lead')
            ->assertDontSee('Hidden Teammate');

        try {
            Livewire::actingAs($agent)
                ->test(LeadBoard::class)
                ->call('moveLead', $theirs->id, $contacted->id);

            $this->fail('Expected moving a hidden lead to fail.');
        } catch (ModelNotFoundException) {
            $this->assertSame($status->id, $theirs->fresh()->lead_status_id);
        }
    }

    public function test_moving_another_offices_lead_is_not_found(): void
    {
        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $agent = User::factory()->for($miami)->create();
        $new = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $contacted = LeadStatus::factory()->create(['name' => 'Contacted', 'slug' => 'contacted']);
        $otherLead = Lead::factory()->recycle($boston)->create([
            'lead_status_id' => $new->id,
        ]);

        try {
            Livewire::actingAs($agent)
                ->test(LeadBoard::class)
                ->call('moveLead', $otherLead->id, $contacted->id);

            $this->fail('Expected moving another office lead to fail.');
        } catch (ModelNotFoundException) {
            $this->assertSame($new->id, $otherLead->fresh()->lead_status_id);
        }
    }

    public function test_board_shows_the_same_filter_fields_as_the_list(): void
    {
        $agent = User::factory()->create();

        Livewire::actingAs($agent)
            ->test(LeadBoard::class)
            ->assertFormFieldExists('type', 'filtersForm')
            ->assertFormFieldExists('lead_status_id', 'filtersForm')
            ->assertFormFieldExists('lead_source_id', 'filtersForm')
            ->assertFormFieldExists('agents', 'filtersForm')
            ->assertFormFieldIsHidden('location_id', 'filtersForm');
    }

    public function test_super_admin_can_filter_the_board_by_location(): void
    {
        $miami = Location::factory()->create(['name' => 'Miami']);
        $boston = Location::factory()->create(['name' => 'Boston']);
        $superAdmin = User::factory()->superAdmin()->create();
        $status = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        Lead::factory()->recycle($miami)->create([
            'first_name' => 'Miami',
            'last_name' => 'Lead',
            'lead_status_id' => $status->id,
        ]);
        Lead::factory()->recycle($boston)->create([
            'first_name' => 'Boston',
            'last_name' => 'Lead',
            'lead_status_id' => $status->id,
        ]);

        Livewire::actingAs($superAdmin)
            ->test(LeadBoard::class)
            ->assertFormFieldIsVisible('location_id', 'filtersForm')
            ->assertSee(['Miami Lead', 'Boston Lead'])
            ->set('filters.location_id', $miami->id)
            ->assertSee('Miami Lead')
            ->assertDontSee('Boston Lead');
    }

    public function test_board_filters_by_type_source_status_and_agent(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create(['name' => 'Assigned Agent']);
        $otherAgent = User::factory()->for($location)->create(['name' => 'Other Agent']);
        $new = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $contacted = LeadStatus::factory()->create(['name' => 'Contacted', 'slug' => 'contacted']);
        $zillow = LeadSource::factory()->create(['name' => 'Zillow']);
        $website = LeadSource::factory()->create(['name' => 'Website']);

        $match = Lead::factory()->recycle($location)->create([
            'first_name' => 'Match',
            'last_name' => 'Lead',
            'type' => SaleType::Buyer,
            'lead_status_id' => $new->id,
            'lead_source_id' => $zillow->id,
        ]);
        $match->agents()->attach($agent);

        $otherType = Lead::factory()->recycle($location)->create([
            'first_name' => 'Seller',
            'last_name' => 'Lead',
            'type' => SaleType::Seller,
            'lead_status_id' => $new->id,
            'lead_source_id' => $zillow->id,
        ]);
        $otherType->agents()->attach($agent);

        $otherSource = Lead::factory()->recycle($location)->create([
            'first_name' => 'Website',
            'last_name' => 'Lead',
            'type' => SaleType::Buyer,
            'lead_status_id' => $new->id,
            'lead_source_id' => $website->id,
        ]);
        $otherSource->agents()->attach($agent);

        $otherStatus = Lead::factory()->recycle($location)->create([
            'first_name' => 'Contacted',
            'last_name' => 'Lead',
            'type' => SaleType::Buyer,
            'lead_status_id' => $contacted->id,
            'lead_source_id' => $zillow->id,
        ]);
        $otherStatus->agents()->attach($agent);

        $otherAssignee = Lead::factory()->recycle($location)->create([
            'first_name' => 'Other',
            'last_name' => 'Assignee',
            'type' => SaleType::Buyer,
            'lead_status_id' => $new->id,
            'lead_source_id' => $zillow->id,
        ]);
        $otherAssignee->agents()->attach($otherAgent);

        Livewire::actingAs($agent)
            ->test(LeadBoard::class)
            ->set('filters', [
                'type' => SaleType::Buyer->value,
                'lead_status_id' => $new->id,
                'lead_source_id' => $zillow->id,
                'agents' => $agent->id,
            ])
            ->assertSeeHtml('data-lead-id="'.$match->id.'"')
            ->assertDontSeeHtml([
                'data-lead-id="'.$otherType->id.'"',
                'data-lead-id="'.$otherSource->id.'"',
                'data-lead-id="'.$otherStatus->id.'"',
                'data-lead-id="'.$otherAssignee->id.'"',
            ]);
    }

    public function test_moving_a_lead_updates_the_column_counts(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $new = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $contacted = LeadStatus::factory()->create(['name' => 'Contacted', 'slug' => 'contacted']);
        $lead = Lead::factory()->recycle($location)->create([
            'lead_status_id' => $new->id,
        ]);

        Livewire::actingAs($agent)
            ->test(LeadBoard::class)
            ->assertSeeHtml('refreshLeadBoardCounts')
            ->assertSeeHtmlInOrder([
                'New',
                'data-count="1"',
                'Contacted',
                'data-count="0"',
            ])
            ->call('moveLead', $lead->id, $contacted->id)
            ->assertHasNoErrors()
            ->assertSeeHtmlInOrder([
                'New',
                'data-count="0"',
                'Contacted',
                'data-count="1"',
            ]);

        $this->assertSame($contacted->id, $lead->fresh()->lead_status_id);
    }
}
