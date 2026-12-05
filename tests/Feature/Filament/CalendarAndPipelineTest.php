<?php

namespace Tests\Feature\Filament;

use App\Enums\MilestoneAnchor;
use App\Filament\Pages\Calendar;
use App\Filament\Pages\PendingPipeline;
use App\Filament\Pages\Today;
use App\Models\Lead;
use App\Models\Location;
use App\Models\MilestoneTemplate;
use App\Models\Sale;
use App\Models\SaleStatus;
use App\Models\Showing;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CalendarAndPipelineTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_an_agent_does_not_see_another_agents_unshared_sale(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $pending = $this->pendingStatus();

        $mine = $this->saleFor($agent, $pending, '14 Agent Lane', '2026-06-20');
        $theirs = $this->saleFor($teammate, $pending, '88 Teammate Lane', '2026-06-21');

        $this->actingAs($agent)->get(Calendar::getUrl(isAbsolute: false))->assertOk();

        Livewire::actingAs($agent)
            ->test(Calendar::class)
            ->assertSee('14 Agent Lane')
            ->assertDontSee('88 Teammate Lane');

        Livewire::actingAs($agent)
            ->test(PendingPipeline::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs]);
    }

    public function test_an_office_manager_sees_the_office_and_not_another_office(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $pending = $this->pendingStatus();
        $localAgent = User::factory()->for($downtown)->create();
        $otherAgent = User::factory()->for($westside)->create();

        $local = $this->saleFor($localAgent, $pending, '10 Downtown Street', '2026-06-18');
        $other = $this->saleFor($otherAgent, $pending, '50 Westside Street', '2026-06-18');

        Livewire::actingAs($manager)
            ->test(Calendar::class)
            ->assertSee('10 Downtown Street')
            ->assertDontSee('50 Westside Street');

        Livewire::actingAs($manager)
            ->test(PendingPipeline::class)
            ->assertCanSeeTableRecords([$local])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableFilterHidden('location_id');
    }

    public function test_a_broker_sees_both_offices_and_can_filter_the_pipeline_and_calendar(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $broker = User::factory()->broker()->create();
        $pending = $this->pendingStatus();
        $downtownAgent = User::factory()->for($downtown)->create();
        $westsideAgent = User::factory()->for($westside)->create();

        $downtownSale = $this->saleFor($downtownAgent, $pending, '10 Downtown Street', '2026-06-18');
        $westsideSale = $this->saleFor($westsideAgent, $pending, '50 Westside Street', '2026-06-18');

        Livewire::actingAs($broker)
            ->test(Calendar::class)
            ->assertSee('10 Downtown Street')
            ->assertSee('50 Westside Street')
            ->set('locationId', (string) $westside->id)
            ->assertSee('50 Westside Street')
            ->assertDontSee('10 Downtown Street');

        Livewire::actingAs($broker)
            ->test(PendingPipeline::class)
            ->assertCanSeeTableRecords([$downtownSale, $westsideSale])
            ->filterTable('location_id', $downtown->id)
            ->assertCanSeeTableRecords([$downtownSale])
            ->assertCanNotSeeTableRecords([$westsideSale]);
    }

    public function test_a_super_admin_can_open_the_calendar_and_not_today(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->get(Calendar::getUrl(isAbsolute: false))
            ->assertOk();

        $this->actingAs($admin)
            ->get(Today::getUrl(isAbsolute: false))
            ->assertForbidden();

        $this->actingAs($admin)
            ->get(PendingPipeline::getUrl(isAbsolute: false))
            ->assertOk();
    }

    public function test_the_pipeline_highlights_an_overdue_milestone_and_a_close_within_seven_days(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $pending = $this->pendingStatus();
        $overdue = $this->saleFor($agent, $pending, '1 Overdue Road', '2026-06-20', '2026-05-01');
        $soon = $this->saleFor($agent, $pending, '2 Soon Road', '2026-06-18');

        Livewire::actingAs($agent)
            ->test(PendingPipeline::class)
            ->assertCanSeeTableRecords([$overdue, $soon])
            ->assertSee('Overdue')
            ->assertSee('Closing soon')
            ->assertSee('Inspection');
    }

    public function test_the_calendar_agenda_includes_a_showing_and_an_overdue_milestone(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $pending = $this->pendingStatus();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Casey',
            'last_name' => 'Buyer',
        ]);
        $sale = $this->saleFor($agent, $pending, '9 Calendar Court', '2026-06-20', '2026-05-20', $lead);

        Showing::factory()->for($lead)->create([
            'user_id' => $agent->id,
            'sale_id' => $sale->id,
            'starts_at' => '2026-06-16 14:00:00',
        ]);

        Livewire::actingAs($agent)
            ->test(Calendar::class)
            ->call('showAgenda')
            ->assertSee('Inspection')
            ->assertSee('Casey Buyer')
            ->assertSee('9 Calendar Court');
    }

    private function pendingStatus(): SaleStatus
    {
        return SaleStatus::query()->firstOrCreate(
            ['slug' => 'pending'],
            ['name' => 'Pending'],
        );
    }

    private function saleFor(
        User $agent,
        SaleStatus $pending,
        string $address,
        string $expectedClose,
        ?string $contractDate = null,
        ?Lead $lead = null,
    ): Sale {
        $lead ??= Lead::factory()->recycle($agent->location)->create();
        $template = MilestoneTemplate::query()->firstOrCreate(
            [
                'location_id' => $agent->location_id,
                'name' => 'Contract to close',
            ],
            [
                'is_default' => true,
                'sale_type' => null,
            ],
        );

        if ($template->steps()->doesntExist()) {
            $template->steps()->create([
                'name' => 'Inspection',
                'slug' => 'inspection',
                'sort_order' => 1,
                'anchor' => MilestoneAnchor::Contract,
                'offset_days' => 10,
            ]);
            $template->steps()->create([
                'name' => 'Closing',
                'slug' => 'closing',
                'sort_order' => 2,
                'anchor' => MilestoneAnchor::Close,
                'offset_days' => 0,
            ]);
        }

        $sale = Sale::factory()->withoutAgents()->for($lead)->create([
            'sale_status_id' => $pending->id,
            'street_address' => $address,
            'closed_at' => null,
            'contracted_at' => null,
            'expected_close_at' => null,
        ]);
        $sale->agents()->attach($agent->id, [
            'commission_percent' => 100,
            'net_commission' => '0.00',
        ]);
        $sale->update([
            'contracted_at' => $contractDate ?? '2026-06-10',
            'expected_close_at' => $expectedClose,
        ]);

        return $sale->fresh();
    }
}
