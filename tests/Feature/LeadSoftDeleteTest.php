<?php

namespace Tests\Feature;

use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\LeadBoard;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\Sale;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class LeadSoftDeleteTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_office_manager_can_trash_and_restore_a_lead_in_their_office(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
            'last_name' => 'Trashed',
        ]);
        $lead->agents()->attach($agent);
        $task = Task::factory()->for($lead)->for($agent)->create();

        $this->assertTrue($manager->can('delete', $lead));
        $this->assertFalse($agent->can('delete', $lead));
        $this->assertFalse($manager->can('forceDelete', $lead));

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callTableAction('delete', $lead);

        $this->assertSoftDeleted($lead);
        $lead = Lead::withTrashed()->findOrFail($lead->id);
        $task = Task::query()->findOrFail($task->id);
        $this->assertFalse($agent->can('view', $lead));
        $this->assertTrue($manager->can('view', $lead));
        $this->assertTrue($manager->can('restore', $lead));
        $this->assertFalse($agent->can('update', $task));

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->assertCanNotSeeTableRecords([$lead]);

        Livewire::actingAs($agent)
            ->test(ListTasks::class)
            ->assertCanNotSeeTableRecords([$task]);

        Livewire::actingAs($manager)
            ->test(ListTasks::class)
            ->assertCanNotSeeTableRecords([$task]);

        $this->actingAs($agent)
            ->get(LeadResource::getUrl('edit', ['record' => $lead], isAbsolute: false))
            ->assertNotFound();

        $this->actingAs($manager)
            ->get(LeadResource::getUrl('edit', ['record' => $lead], isAbsolute: false))
            ->assertOk();

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->filterTable('trashed', false)
            ->assertCanSeeTableRecords([$lead])
            ->callTableAction('restore', $lead);

        $this->assertNotSoftDeleted($lead);
        $lead = Lead::query()->findOrFail($lead->id);
        $task = Task::query()->findOrFail($task->id);
        $this->assertTrue($agent->can('view', $lead));
        $this->assertTrue($agent->can('update', $task));

        Livewire::actingAs($agent)
            ->test(ListTasks::class)
            ->assertCanSeeTableRecords([$task]);
    }

    public function test_trashed_lead_stays_off_the_board_and_out_of_search(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $status = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Hidden',
            'last_name' => 'Fromboard',
            'lead_status_id' => $status->id,
        ]);
        $lead->delete();

        Livewire::actingAs($manager)
            ->test(LeadBoard::class)
            ->assertDontSee('Hidden Fromboard');

        $this->actingAs($manager);
        Filament::setCurrentPanel(Filament::getPanel('app'));

        $titles = LeadResource::getGlobalSearchResults('Fromboard')
            ->map(fn ($result): string => $result->title)
            ->all();

        $this->assertNotContains('Hidden Fromboard', $titles);
    }

    public function test_trashing_a_lead_hides_its_sale_until_restore_and_keeps_the_unique_sale(): void
    {
        $location = Location::factory()->create();
        $lead = Lead::factory()->recycle($location)->create();
        $sale = Sale::factory()->withoutAgents()->for($lead)->create();

        $lead->delete();

        $this->assertNull(Sale::query()->find($sale->id));
        $lead->unsetRelation('sale');
        $this->assertNotNull($lead->sale);
        $this->assertSame(1, Sale::withoutGlobalScope('lead_not_trashed')->where('lead_id', $lead->id)->count());

        try {
            Sale::factory()->withoutAgents()->create([
                'lead_id' => $lead->id,
                'location_id' => $lead->location_id,
                'sale_type' => $lead->type,
            ]);
            $this->fail('A trashed lead still owns its sale.');
        } catch (QueryException) {
            $this->assertSame(1, Sale::withoutGlobalScope('lead_not_trashed')->where('lead_id', $lead->id)->count());
        }

        $lead->restore();

        $this->assertNotNull(Sale::query()->find($sale->id));
    }

    public function test_broker_can_force_delete_a_lead_without_a_sale_and_not_one_with_a_sale(): void
    {
        $broker = User::factory()->broker()->create();
        $manager = User::factory()->officeManager()->create();
        $empty = Lead::factory()->create();
        $withSale = Lead::factory()->create();
        Sale::factory()->withoutAgents()->for($withSale)->create();

        $this->assertTrue($broker->can('forceDelete', $empty));
        $this->assertFalse($broker->can('forceDelete', $withSale));
        $this->assertFalse($manager->can('forceDelete', $empty));

        $empty->forceDelete();

        $this->assertNull(Lead::withTrashed()->find($empty->id));

        $this->expectException(ValidationException::class);
        $withSale->forceDelete();
    }

    public function test_open_plan_task_is_not_actionable_while_the_lead_is_trashed(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($agent);
        $task = Task::factory()->for($lead)->for($agent)->create([
            'notes' => 'Call from the plan',
        ]);

        $lead->delete();

        $task = Task::query()->findOrFail($task->id);
        $this->assertTrue($manager->can('view', $task));
        $this->assertFalse($manager->can('update', $task));
        $this->assertFalse($agent->can('view', $task));

        $lead->restore();

        $task = Task::query()->findOrFail($task->id);
        $this->assertTrue($manager->can('update', $task));
        $this->assertTrue($agent->can('update', $task));
    }
}
