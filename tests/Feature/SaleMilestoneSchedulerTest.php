<?php

namespace Tests\Feature;

use App\Enums\LeadActivityType;
use App\Enums\MilestoneAnchor;
use App\Enums\MilestoneStatus;
use App\Enums\SaleType;
use App\Enums\TaskType;
use App\Models\Lead;
use App\Models\Location;
use App\Models\MilestoneTemplate;
use App\Models\Sale;
use App\Models\SaleMilestone;
use App\Models\SaleStatus;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskDueNotification;
use App\Support\DefaultMilestoneSteps;
use App\Support\SaleMilestoneScheduler;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SaleMilestoneSchedulerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_applying_a_template_dates_steps_from_the_contract_and_the_close(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['agent' => $agent, 'sale' => $sale] = $this->pendingSale();

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $this->assertSame([
            'under_contract' => '2026-06-01',
            'inspection' => '2026-06-11',
            'appraisal' => '2026-06-15',
            'financing' => '2026-06-22',
            'clear_to_close' => '2026-07-12',
            'closing' => '2026-07-15',
        ], $this->dueDates($sale));

        $this->assertSame(6, $sale->tasks()->where('type', TaskType::Milestone)->count());
        $this->assertTrue($sale->tasks()->where('type', TaskType::Milestone)->where('user_id', '!=', $agent->id)->doesntExist());
    }

    public function test_a_missing_close_date_leaves_close_anchored_steps_undated(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['sale' => $sale] = $this->pendingSale();

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => null,
        ]);

        $milestones = $sale->milestones()->get()->keyBy('slug');

        $this->assertSame('2026-06-11', $milestones['inspection']->due_on?->toDateString());
        $this->assertNull($milestones['clear_to_close']->due_on);
        $this->assertNull($milestones['closing']->due_on);
        $this->assertTrue($milestones['clear_to_close']->needsCloseDate());
        $this->assertTrue($milestones['closing']->needsCloseDate());
        $this->assertEqualsCanonicalizing(
            ['Appraisal', 'Financing contingency', 'Inspection', 'Under contract'],
            $sale->tasks()->where('type', TaskType::Milestone)->pluck('notes')->all(),
        );
    }

    public function test_changing_the_contract_date_moves_only_open_steps_that_still_use_the_offset(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['agent' => $agent, 'sale' => $sale] = $this->pendingSale();

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $inspection = $sale->milestones()->where('slug', 'inspection')->firstOrFail();
        $appraisal = $sale->milestones()->where('slug', 'appraisal')->firstOrFail();
        $inspection->markCompleted($agent);
        $appraisal->due_on = '2026-06-20';
        $appraisal->due_date_overridden = true;
        $appraisal->save();

        $sale->update(['contracted_at' => '2026-06-06']);

        $this->assertSame([
            'under_contract' => '2026-06-06',
            'inspection' => '2026-06-11',
            'appraisal' => '2026-06-20',
            'financing' => '2026-06-27',
            'clear_to_close' => '2026-07-12',
            'closing' => '2026-07-15',
        ], $this->dueDates($sale));
        $this->assertSame(MilestoneStatus::Completed, $inspection->fresh()->status);
    }

    public function test_date_math_stays_on_the_calendar_day_across_daylight_saving(): void
    {
        $this->travelTo('2026-03-08 12:00:00');
        ['sale' => $sale, 'template' => $template] = $this->pendingSale(withSteps: false);

        $template->steps()->create([
            'name' => 'Under contract',
            'slug' => 'under_contract',
            'sort_order' => 1,
            'anchor' => MilestoneAnchor::Contract,
            'offset_days' => 0,
        ]);
        $template->steps()->create([
            'name' => 'Next day',
            'slug' => 'next_day',
            'sort_order' => 2,
            'anchor' => MilestoneAnchor::Contract,
            'offset_days' => 1,
        ]);
        $template->steps()->create([
            'name' => 'Day after',
            'slug' => 'day_after',
            'sort_order' => 3,
            'anchor' => MilestoneAnchor::Contract,
            'offset_days' => 2,
        ]);

        $sale->update([
            'contracted_at' => '2026-03-07',
            'expected_close_at' => '2026-03-20',
        ]);

        $this->assertSame('2026-03-07', $sale->milestones()->where('slug', 'under_contract')->firstOrFail()->due_on?->toDateString());
        $this->assertSame('2026-03-08', $sale->milestones()->where('slug', 'next_day')->firstOrFail()->due_on?->toDateString());
        $this->assertSame('2026-03-09', $sale->milestones()->where('slug', 'day_after')->firstOrFail()->due_on?->toDateString());
        $this->assertSame('America/New_York', config('app.timezone'));
    }

    public function test_a_contract_date_is_applied_once_and_a_closed_sale_does_not_get_a_template(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['sale' => $sale, 'closed' => $closed] = $this->pendingSale();

        $this->assertSame(0, $sale->milestones()->count());

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);
        $sale->update(['contracted_at' => '2026-06-03']);

        $this->assertSame(6, $sale->milestones()->count());

        ['sale' => $closedSale] = $this->pendingSale();
        $closedSale->update([
            'sale_status_id' => $closed->id,
            'closed_at' => '2026-06-01',
            'contracted_at' => '2026-05-01',
        ]);

        $this->assertSame(0, $closedSale->milestones()->count());
    }

    public function test_editing_the_template_does_not_rewrite_milestones_already_on_a_sale(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['sale' => $sale, 'template' => $template] = $this->pendingSale();

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $step = $template->steps()->where('slug', 'inspection')->firstOrFail();
        $step->update([
            'name' => 'Home inspection',
            'offset_days' => 99,
        ]);

        $milestone = $sale->milestones()->where('slug', 'inspection')->firstOrFail();

        $this->assertSame('Inspection', $milestone->name);
        $this->assertSame(10, $milestone->offset_days);
        $this->assertSame('2026-06-11', $milestone->due_on?->toDateString());
    }

    public function test_closing_a_sale_completes_closing_and_stops_reminders_until_it_is_pending_again(): void
    {
        $this->travelTo('2026-06-15 15:00:00');
        Notification::fake();
        ['agent' => $agent, 'sale' => $sale, 'pending' => $pending, 'closed' => $closed] = $this->pendingSale();

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $sale->update([
            'sale_status_id' => $closed->id,
            'closed_at' => '2026-07-15',
        ]);

        $closing = $sale->milestones()->where('slug', 'closing')->firstOrFail();
        $inspection = $sale->milestones()->where('slug', 'inspection')->firstOrFail();

        $this->assertSame(MilestoneStatus::Completed, $closing->status);
        $this->assertNotNull($closing->completed_at);
        $this->assertNotNull($closing->task()->first()?->completed_at);
        $this->assertSame(MilestoneStatus::Open, $inspection->status);
        $this->assertNull($inspection->task()->first()?->completed_at);

        $this->artisan('tasks:send-due-reminders')->assertSuccessful();
        Notification::assertNothingSent();

        $sale->update([
            'sale_status_id' => $pending->id,
            'closed_at' => null,
        ]);

        $this->artisan('tasks:send-due-reminders')->assertSuccessful();
        Notification::assertSentTo($agent, TaskDueNotification::class);
        $this->assertSame(MilestoneStatus::Completed, $closing->fresh()->status);
        $this->assertSame(MilestoneStatus::Open, $inspection->fresh()->status);
    }

    public function test_cancelling_a_sale_skips_open_milestones_and_stops_reminders(): void
    {
        $this->travelTo('2026-06-15 15:00:00');
        Notification::fake();
        ['agent' => $agent, 'sale' => $sale, 'cancelled' => $cancelled] = $this->pendingSale();

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $sale->milestones()->where('slug', 'under_contract')->firstOrFail()->markCompleted($agent);

        $sale->update([
            'sale_status_id' => $cancelled->id,
            'closed_at' => null,
        ]);

        $milestones = $sale->milestones()->get()->keyBy('slug');

        $this->assertSame(MilestoneStatus::Completed, $milestones['under_contract']->status);
        $this->assertSame(MilestoneStatus::Skipped, $milestones['inspection']->status);
        $this->assertSame(MilestoneStatus::Skipped, $milestones['closing']->status);
        $this->assertSame(0, $sale->tasks()->where('type', TaskType::Milestone)->whereNull('completed_at')->count());

        $this->artisan('tasks:send-due-reminders')->assertSuccessful();
        Notification::assertNothingSent();
    }

    public function test_completing_a_milestone_completes_its_task_and_the_task_completes_the_milestone(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['agent' => $agent, 'sale' => $sale] = $this->pendingSale();

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $inspection = $sale->milestones()->where('slug', 'inspection')->firstOrFail();
        $inspection->markCompleted($agent);

        $task = $inspection->task()->first();

        $this->assertInstanceOf(Task::class, $task);
        $this->assertNotNull($task->completed_at);
        $activity = $sale->lead->activities()->first();
        $this->assertNotNull($activity);
        $this->assertSame(LeadActivityType::Note, $activity->type);
        $this->assertSame('Inspection', $activity->body);

        $appraisal = $sale->milestones()->where('slug', 'appraisal')->firstOrFail();
        $appraisalTask = $appraisal->task()->firstOrFail();
        $appraisalTask->complete($agent);

        $this->assertSame(MilestoneStatus::Completed, $appraisal->fresh()->status);
        $this->assertSame($agent->id, $appraisal->fresh()->completed_by);
    }

    public function test_a_due_milestone_task_notifies_the_assignee(): void
    {
        $this->travelTo('2026-06-01 15:00:00');
        Notification::fake();
        ['agent' => $agent, 'sale' => $sale] = $this->pendingSale();
        $sale->lead->update([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ]);

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $this->artisan('tasks:send-due-reminders')->assertSuccessful();
        $this->artisan('tasks:send-due-reminders')->assertSuccessful();

        Notification::assertSentToTimes($agent, TaskDueNotification::class, 1);
        Notification::assertSentTo($agent, TaskDueNotification::class, function (TaskDueNotification $notification) use ($agent): bool {
            $this->assertSame('Follow-up deadline due for Ada Lovelace', $notification->toDatabase($agent)['title']);

            return true;
        });
    }

    public function test_an_office_manager_saving_the_sale_does_not_take_the_deadline_task(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['agent' => $agent, 'manager' => $manager, 'sale' => $sale] = $this->pendingSale();

        $this->actingAs($manager);

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $this->assertSame(
            [$agent->id],
            $sale->tasks()->where('type', TaskType::Milestone)->pluck('user_id')->unique()->values()->all(),
        );
    }

    public function test_replace_rebuilds_milestones_and_missing_adds_only_absent_steps(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['agent' => $agent, 'sale' => $sale, 'template' => $template] = $this->pendingSale();

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $inspection = $sale->milestones()->where('slug', 'inspection')->firstOrFail();
        $inspection->markCompleted($agent);
        $sale->milestones()->where('slug', 'appraisal')->delete();

        app(SaleMilestoneScheduler::class)->apply($sale, $template, SaleMilestoneScheduler::Missing);

        $this->assertSame(MilestoneStatus::Completed, $sale->milestones()->where('slug', 'inspection')->firstOrFail()->status);
        $this->assertSame(MilestoneStatus::Open, $sale->milestones()->where('slug', 'appraisal')->firstOrFail()->status);
        $this->assertSame(6, $sale->milestones()->count());

        app(SaleMilestoneScheduler::class)->apply($sale, $template, SaleMilestoneScheduler::Replace);

        $this->assertSame(6, $sale->milestones()->count());
        $this->assertTrue($sale->milestones()->where('status', MilestoneStatus::Completed)->doesntExist());
    }

    public function test_only_one_default_template_stays_default_for_an_office(): void
    {
        $location = Location::factory()->create();
        $first = MilestoneTemplate::factory()->default()->create([
            'location_id' => $location->id,
            'name' => 'First',
        ]);
        MilestoneTemplate::factory()->default()->create([
            'location_id' => $location->id,
            'name' => 'Second',
        ]);

        $this->assertFalse($first->fresh()->is_default);
        $this->assertSame(1, MilestoneTemplate::query()->where('location_id', $location->id)->where('is_default', true)->count());
    }

    public function test_a_buyer_template_is_not_applied_to_a_seller_sale(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        ['sale' => $sale, 'template' => $template] = $this->pendingSale(withSteps: false);
        $template->update([
            'is_default' => true,
            'sale_type' => SaleType::Buyer,
        ]);
        $template->steps()->create([
            'name' => 'Under contract',
            'slug' => 'under_contract',
            'sort_order' => 1,
            'anchor' => MilestoneAnchor::Contract,
            'offset_days' => 0,
        ]);
        $sale->lead->update(['type' => SaleType::Seller]);

        $sale->update([
            'contracted_at' => '2026-06-01',
            'expected_close_at' => '2026-07-15',
        ]);

        $this->assertSame(0, $sale->milestones()->count());
    }

    /**
     * @return array{agent: User, manager: User, sale: Sale, template: MilestoneTemplate, pending: SaleStatus, closed: SaleStatus, cancelled: SaleStatus}
     */
    private function pendingSale(bool $withSteps = true): array
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $pending = SaleStatus::query()->firstOrCreate(
            ['slug' => 'pending'],
            ['name' => 'Pending'],
        );
        $closed = SaleStatus::query()->firstOrCreate(
            ['slug' => 'closed'],
            ['name' => 'Closed'],
        );
        $cancelled = SaleStatus::query()->firstOrCreate(
            ['slug' => 'cancelled'],
            ['name' => 'Cancelled'],
        );

        $template = MilestoneTemplate::factory()->default()->create([
            'location_id' => $location->id,
        ]);

        if ($withSteps) {
            foreach (DefaultMilestoneSteps::definitions() as $step) {
                $template->steps()->create($step);
            }
        }

        $lead = Lead::factory()->recycle($location)->create();
        $sale = Sale::factory()->withoutAgents()->for($lead)->create([
            'sale_status_id' => $pending->id,
            'closed_at' => null,
            'contracted_at' => null,
            'expected_close_at' => null,
        ]);
        $sale->agents()->attach($agent->id, [
            'commission_percent' => 100,
            'net_commission' => '0.00',
        ]);

        return [
            'agent' => $agent,
            'manager' => $manager,
            'sale' => $sale->fresh(),
            'template' => $template,
            'pending' => $pending,
            'closed' => $closed,
            'cancelled' => $cancelled,
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function dueDates(Sale $sale): array
    {
        return $sale->milestones()
            ->orderBy('sort_order')
            ->get()
            ->mapWithKeys(fn (SaleMilestone $milestone): array => [
                $milestone->slug => $milestone->due_on?->toDateString(),
            ])
            ->all();
    }
}
