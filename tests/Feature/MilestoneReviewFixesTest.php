<?php

namespace Tests\Feature;

use App\Enums\MilestoneStatus;
use App\Enums\TaskType;
use App\Filament\Pages\Calendar;
use App\Filament\Pages\PendingPipeline;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\RelationManagers\ShowingsRelationManager;
use App\Filament\Resources\Sales\Pages\EditSale;
use App\Filament\Resources\Sales\RelationManagers\MilestonesRelationManager;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Models\Lead;
use App\Models\Location;
use App\Models\MilestoneTemplate;
use App\Models\Sale;
use App\Models\SaleStatus;
use App\Models\Task;
use App\Models\User;
use App\Support\ClosingCalendar;
use App\Support\DefaultMilestoneSteps;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;
use Throwable;

class MilestoneReviewFixesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_showing_assignee_options_stay_inside_the_leads_office(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $manager = User::factory()->officeManager()->for($downtown)->create(['name' => 'Downtown Admin']);
        $agent = User::factory()->for($downtown)->create(['name' => 'Downtown Agent']);
        $deactivated = User::factory()->for($downtown)->deactivated()->create(['name' => 'Former Agent']);
        $westsideAdmin = User::factory()->officeManager()->for($westside)->create(['name' => 'Westside Admin']);
        $lead = Lead::factory()->recycle($downtown)->create();

        $names = Livewire::actingAs($manager)
            ->test(ShowingsRelationManager::class, [
                'ownerRecord' => $lead,
                'pageClass' => EditLead::class,
            ])
            ->mountTableAction('create')
            ->assertSee('Log showing')
            ->instance()
            ->getSchema('mountedActionSchema0')
            ?->getComponentByStatePath('user_id');

        $this->assertInstanceOf(Select::class, $names);

        $options = $names->getOptions();
        $labels = array_values($options);

        $this->assertContains('Downtown Agent', $labels);
        $this->assertNotContains('Westside Admin', $labels);
        $this->assertNotContains('Former Agent', $labels);
        $this->assertArrayNotHasKey($westsideAdmin->id, $options);
        $this->assertArrayNotHasKey($deactivated->id, $options);
        $this->assertArrayHasKey($agent->id, $options);

        Livewire::actingAs($manager)
            ->test(ShowingsRelationManager::class, [
                'ownerRecord' => $lead,
                'pageClass' => EditLead::class,
            ])
            ->callTableAction('create', data: [
                'starts_at' => '2026-06-16 14:00:00',
                'user_id' => $westsideAdmin->id,
            ])
            ->assertHasTableActionErrors(['user_id']);
    }

    public function test_a_past_expected_close_is_overdue_and_not_closing_soon(): void
    {
        $this->travelTo('2026-12-05 12:00:00');
        $agent = User::factory()->create();
        $pending = SaleStatus::query()->firstOrCreate(['slug' => 'pending'], ['name' => 'Pending']);
        $past = $this->pendingSale($agent, $pending, '1 Slipped Road', '2025-06-15');

        Livewire::actingAs($agent)
            ->test(PendingPipeline::class)
            ->assertCanSeeTableRecords([$past])
            ->assertSee('Overdue')
            ->assertDontSee('Closing soon');

        $soon = $this->pendingSale($agent, $pending, '2 Soon Road', '2026-12-08');

        Livewire::actingAs($agent)
            ->test(PendingPipeline::class)
            ->assertCanSeeTableRecords([$past, $soon])
            ->assertSee('Closing soon');
    }

    public function test_the_milestone_migration_rolls_back(): void
    {
        $this->assertTrue(Schema::hasColumn('tasks', 'sale_milestone_id'));

        $migration = require database_path('migrations/2026_12_06_180000_add_transaction_milestones_and_showings.php');
        $downError = null;

        try {
            $migration->down();
        } catch (Throwable $exception) {
            $downError = $exception->getMessage();
        }

        if ($downError === null) {
            $this->assertFalse(Schema::hasTable('showings'));
            $this->assertFalse(Schema::hasTable('sale_milestones'));
            $this->assertFalse(Schema::hasColumn('tasks', 'sale_milestone_id'));
            $this->assertFalse(Schema::hasColumn('sales', 'contracted_at'));
            $migration->up();
        }

        $this->assertNull($downError, $downError ?? '');
        $this->assertTrue(Schema::hasColumn('tasks', 'sale_milestone_id'));
        $this->assertTrue(Schema::hasTable('showings'));
    }

    public function test_removing_the_primary_agent_moves_deadline_tasks_to_the_next_agent(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        $location = Location::factory()->create();
        $primary = User::factory()->for($location)->create();
        $other = User::factory()->for($location)->create();
        $pending = SaleStatus::query()->firstOrCreate(['slug' => 'pending'], ['name' => 'Pending']);
        $this->templateFor($location);
        $lead = Lead::factory()->recycle($location)->create();
        $sale = Sale::factory()->withoutAgents()->for($lead)->create([
            'sale_status_id' => $pending->id,
            'closed_at' => null,
        ]);
        $sale->agents()->attach($primary->id, [
            'commission_percent' => 60,
            'net_commission' => '0.00',
        ]);
        $sale->agents()->attach($other->id, [
            'commission_percent' => 40,
            'net_commission' => '0.00',
        ]);
        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $task = $sale->tasks()->where('type', TaskType::Milestone)->firstOrFail();
        $this->assertSame($primary->id, $task->user_id);

        $sale->agents()->detach($primary->id);

        $this->assertSame($other->id, $task->fresh()->user_id);

        $sale->agents()->detach($other->id);

        $cleared = $task->fresh();
        $this->assertNull($cleared->user_id);
        $this->assertTrue($cleared->needs_admin_assignment);
    }

    public function test_a_deadline_task_due_date_cannot_be_edited_or_deleted(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['agent' => $agent, 'sale' => $sale] = $this->datedSale();
        $task = $sale->tasks()->where('type', TaskType::Milestone)->where('notes', 'Inspection')->firstOrFail();
        $dueAt = $task->due_at;

        $this->assertFalse($agent->can('delete', $task));
        $this->assertFalse($task->delete());
        $this->assertNotNull($task->fresh());

        Livewire::actingAs($agent)
            ->test(ListTasks::class)
            ->assertCanSeeTableRecords([$task])
            ->assertSee('Jun 11, 2026')
            ->assertDontSee('00:00:00')
            ->assertTableActionHidden('delete', $task);

        Livewire::actingAs($agent)
            ->test(EditTask::class, ['record' => $task->id])
            ->assertFormFieldExists('due_at', function (DateTimePicker $field): bool {
                return $field->isDisabled();
            })
            ->fillForm([
                'due_at' => '2026-08-01 09:00:00',
                'notes' => 'Still the inspection.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $task->fresh();
        $this->assertSame($dueAt?->toDateTimeString(), $fresh->due_at?->toDateTimeString());
        $this->assertSame('Still the inspection.', $fresh->notes);
    }

    public function test_an_earlier_month_shows_closings_from_that_month(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        $agent = User::factory()->create();
        $closed = SaleStatus::query()->firstOrCreate(['slug' => 'closed'], ['name' => 'Closed']);
        $lead = Lead::factory()->recycle($agent->location)->create();
        $sale = Sale::factory()->withoutAgents()->for($lead)->create([
            'sale_status_id' => $closed->id,
            'street_address' => '4 March Close',
            'closed_at' => '2026-03-02',
        ]);
        $sale->agents()->attach($agent->id, [
            'commission_percent' => 100,
            'net_commission' => '0.00',
        ]);

        $events = app(ClosingCalendar::class)->events(
            $agent,
            now()->setDate(2026, 3, 1)->startOfDay(),
            now()->setDate(2026, 3, 31)->endOfDay(),
        );

        $this->assertTrue($events->contains(fn ($event): bool => str_contains($event->title, '4 March Close')));
    }

    public function test_a_bad_calendar_cursor_falls_back_to_the_current_month(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        $agent = User::factory()->create();

        Livewire::actingAs($agent)
            ->test(Calendar::class)
            ->set('cursor', 'not-a-month')
            ->assertOk()
            ->assertSee('June 2026')
            ->set('cursor', '2026-13')
            ->assertOk()
            ->assertSee('June 2026');

        $this->assertSame('/calendar', Calendar::getUrl(isAbsolute: false));
        $this->assertSame('/pipeline', PendingPipeline::getUrl(isAbsolute: false));
    }

    public function test_a_contract_step_is_capped_at_clear_to_close_unless_the_date_was_edited(): void
    {
        $this->travelTo('2026-12-05 12:00:00');
        ['sale' => $sale, 'agent' => $agent] = $this->datedSale('2026-11-15', '2026-12-06');

        $financing = $sale->milestones()->where('slug', 'financing')->firstOrFail();
        $clear = $sale->milestones()->where('slug', 'clear_to_close')->firstOrFail();

        $this->assertSame(21, $financing->offset_days);
        $this->assertSame('2026-12-03', $clear->due_on?->toDateString());
        $this->assertSame('2026-12-03', $financing->due_on?->toDateString());

        $financing->due_on = '2026-12-10';
        $financing->due_date_overridden = true;
        $financing->save();

        $sale->update(['expected_close_at' => '2026-12-04']);

        $this->assertSame('2026-12-10', $financing->fresh()->due_on?->toDateString());
        $this->assertSame('2026-12-01', $sale->milestones()->where('slug', 'clear_to_close')->firstOrFail()->due_on?->toDateString());
        $this->assertSame($agent->id, $financing->fresh()->task?->user_id);
    }

    public function test_the_calendar_does_not_show_close_and_closing_for_the_same_day(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['agent' => $agent, 'sale' => $sale] = $this->datedSale('2026-06-01', '2026-06-20');

        Livewire::actingAs($agent)
            ->test(Calendar::class)
            ->assertSee('Closing · '.$sale->street_address)
            ->assertDontSee('Close · '.$sale->street_address);
    }

    public function test_completing_a_milestone_asks_for_that_step(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['agent' => $agent, 'sale' => $sale] = $this->datedSale();
        $inspection = $sale->milestones()->where('slug', 'inspection')->firstOrFail();

        Livewire::actingAs($agent)
            ->test(MilestonesRelationManager::class, [
                'ownerRecord' => $sale,
                'pageClass' => EditSale::class,
            ])
            ->mountTableAction('complete', $inspection)
            ->assertMountedActionModalSee('Mark Inspection complete?');
    }

    public function test_clearing_a_date_drops_deadline_tasks_so_reminders_stop_until_the_date_returns(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        Notification::fake();
        ['agent' => $agent, 'sale' => $sale] = $this->datedSale();
        $originalIds = $sale->tasks()->where('type', TaskType::Milestone)->pluck('id');

        $this->assertCount(6, $originalIds);

        $sale->update(['contracted_at' => null]);

        $this->assertEqualsCanonicalizing(
            ['Clear to close', 'Closing'],
            $sale->tasks()->where('type', TaskType::Milestone)->orderBy('notes')->pluck('notes')->all(),
        );

        $sale->update(['expected_close_at' => null]);

        $this->assertSame(0, $sale->tasks()->where('type', TaskType::Milestone)->count());

        $this->travelTo('2026-08-01 12:00:00');
        $this->artisan('tasks:send-due-reminders')->assertSuccessful();
        Notification::assertNothingSent();

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $recreated = $sale->tasks()->where('type', TaskType::Milestone)->get();

        $this->assertCount(6, $recreated);
        $this->assertTrue($recreated->every(fn (Task $task): bool => $task->isOpen()));
        $this->assertTrue($originalIds->intersect($recreated->pluck('id'))->isEmpty());
        $this->assertSame(
            '2026-06-11',
            $recreated->firstWhere('notes', 'Inspection')?->due_at?->toDateString(),
        );
        $this->assertFalse($agent->can('delete', $recreated->first()));
        $this->assertFalse($recreated->first()->delete());
    }

    public function test_cancelling_a_sale_with_no_agent_skips_open_milestones(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        $location = Location::factory()->create();
        $pending = SaleStatus::query()->firstOrCreate(['slug' => 'pending'], ['name' => 'Pending']);
        $cancelled = SaleStatus::query()->firstOrCreate(['slug' => 'cancelled'], ['name' => 'Cancelled']);
        $this->templateFor($location);
        $lead = Lead::factory()->recycle($location)->create();
        $sale = Sale::factory()->withoutAgents()->for($lead)->create([
            'sale_status_id' => $pending->id,
            'closed_at' => null,
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $this->assertSame(6, $sale->milestones()->count());
        $this->assertSame(0, $sale->tasks()->count());

        $sale->update(['sale_status_id' => $cancelled->id]);

        $this->assertSame(6, $sale->milestones()->where('status', MilestoneStatus::Skipped)->count());
        $this->assertSame(0, $sale->milestones()->whereNotNull('completed_by')->count());
    }

    public function test_bulk_delete_keeps_deadline_tasks_and_says_so(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['agent' => $agent, 'sale' => $sale] = $this->datedSale();
        $deadline = $sale->tasks()->where('type', TaskType::Milestone)->firstOrFail();
        $call = Task::factory()->for($sale->lead)->for($agent)->create([
            'type' => TaskType::Call,
            'notes' => 'Ordinary call.',
        ]);

        Livewire::actingAs($agent)
            ->test(ListTasks::class)
            ->callTableBulkAction('delete', [$call, $deadline])
            ->assertNotified('1 deadline task was kept');

        $this->assertNull($call->fresh());
        $this->assertNotNull($deadline->fresh());

        Livewire::actingAs($agent)
            ->test(ListTasks::class)
            ->callTableBulkAction('delete', [$deadline])
            ->assertNotified('1 deadline task was kept');

        $this->assertNotNull($deadline->fresh());
    }

    public function test_closing_a_sale_with_no_agent_still_completes_the_closing_step(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        $location = Location::factory()->create();
        $pending = SaleStatus::query()->firstOrCreate(['slug' => 'pending'], ['name' => 'Pending']);
        $closed = SaleStatus::query()->firstOrCreate(['slug' => 'closed'], ['name' => 'Closed']);
        $this->templateFor($location);
        $lead = Lead::factory()->recycle($location)->create();
        $sale = Sale::factory()->withoutAgents()->for($lead)->create([
            'sale_status_id' => $pending->id,
            'closed_at' => null,
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $this->assertSame(0, $sale->tasks()->count());

        $sale->update([
            'sale_status_id' => $closed->id,
            'closed_at' => '2026-07-15',
        ]);

        $closing = $sale->milestones()->where('slug', 'closing')->firstOrFail();

        $this->assertSame(MilestoneStatus::Completed, $closing->status);
        $this->assertNull($closing->completed_by);
        $this->assertNotNull($closing->completed_at);
    }

    /**
     * @return array{agent: User, sale: Sale}
     */
    private function datedSale(string $contract = '2026-06-01', string $close = '2026-07-15'): array
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $pending = SaleStatus::query()->firstOrCreate(['slug' => 'pending'], ['name' => 'Pending']);
        $this->templateFor($location);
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
            'contracted_at' => $contract,
            'expected_close_at' => $close,
        ]);

        return ['agent' => $agent, 'sale' => $sale->fresh()];
    }

    private function pendingSale(User $agent, SaleStatus $pending, string $address, string $expectedClose): Sale
    {
        $lead = Lead::factory()->recycle($agent->location)->create();
        $sale = Sale::factory()->withoutAgents()->for($lead)->create([
            'sale_status_id' => $pending->id,
            'street_address' => $address,
            'closed_at' => null,
            'contracted_at' => null,
            'expected_close_at' => $expectedClose,
        ]);
        $sale->agents()->attach($agent->id, [
            'commission_percent' => 100,
            'net_commission' => '0.00',
        ]);

        return $sale->fresh();
    }

    private function templateFor(Location $location): MilestoneTemplate
    {
        $template = MilestoneTemplate::factory()->default()->create([
            'location_id' => $location->id,
        ]);

        foreach (DefaultMilestoneSteps::definitions() as $step) {
            $template->steps()->create($step);
        }

        return $template;
    }
}
