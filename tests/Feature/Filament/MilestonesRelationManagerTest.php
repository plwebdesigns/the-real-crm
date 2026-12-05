<?php

namespace Tests\Feature\Filament;

use App\Enums\MilestoneStatus;
use App\Filament\Resources\Sales\Pages\EditSale;
use App\Filament\Resources\Sales\RelationManagers\MilestonesRelationManager;
use App\Filament\Resources\Sales\SaleResource;
use App\Models\Lead;
use App\Models\Location;
use App\Models\MilestoneTemplate;
use App\Models\Sale;
use App\Models\SaleStatus;
use App\Models\User;
use App\Support\DefaultMilestoneSteps;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MilestonesRelationManagerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_an_agent_sees_the_contract_date_and_can_complete_a_milestone(): void
    {
        $this->travelTo('2026-06-15 12:00:00');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $pending = SaleStatus::query()->firstOrCreate(
            ['slug' => 'pending'],
            ['name' => 'Pending'],
        );
        $template = MilestoneTemplate::factory()->default()->create([
            'location_id' => $location->id,
        ]);

        foreach (DefaultMilestoneSteps::definitions() as $step) {
            $template->steps()->create($step);
        }

        $lead = Lead::factory()->recycle($location)->create();
        $sale = Sale::factory()->withoutAgents()->for($lead)->create([
            'sale_status_id' => $pending->id,
            'street_address' => '14 Contract Lane',
            'closed_at' => null,
        ]);
        $sale->agents()->attach($agent->id, [
            'commission_percent' => 100,
            'net_commission' => '0.00',
        ]);
        $sale->update([
            'contracted_at' => '2026-06-01',
        ]);

        $this->actingAs($agent)
            ->get(SaleResource::getUrl('edit', ['record' => $sale], isAbsolute: false))
            ->assertOk()
            ->assertSee('Contract date');

        $inspection = $sale->milestones()->where('slug', 'inspection')->firstOrFail();

        Livewire::actingAs($agent)
            ->test(MilestonesRelationManager::class, [
                'ownerRecord' => $sale,
                'pageClass' => EditSale::class,
            ])
            ->assertSee('Needs a close date')
            ->assertCanSeeTableRecords([$inspection])
            ->callTableAction('complete', $inspection)
            ->assertHasNoTableActionErrors();

        $this->assertSame(MilestoneStatus::Completed, $inspection->fresh()->status);
        $this->assertNotNull($inspection->fresh()->task?->completed_at);
    }
}
