<?php

namespace Tests\Feature;

use App\Enums\ActionPlanEndReason;
use App\Enums\ActionPlanTrigger;
use App\Enums\SaleType;
use App\Enums\TaskType;
use App\Filament\Pages\Today;
use App\Filament\Resources\Leads\Pages\CreateLead;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\RelationManagers\TasksRelationManager;
use App\Filament\Resources\Sales\Pages\CreateSale;
use App\Filament\Widgets\MyTasksTable;
use App\Models\ActionPlan;
use App\Models\ActionPlanEnrollment;
use App\Models\ActionPlanStep;
use App\Models\IntakeEndpoint;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\RoutingPool;
use App\Models\SaleStatus;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskDueNotification;
use App\Support\ActionPlanEnroller;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ActionPlanEnrollmentTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_creating_a_lead_starts_a_matching_new_lead_plan_for_the_assigned_agent(): void
    {
        $this->travelTo('2026-12-04 10:00:00');

        $location = Location::factory()->create();
        $enroller = User::factory()->for($location)->create();
        $agent = User::factory()->for($location)->create();
        $status = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $source = LeadSource::factory()->create(['name' => 'Website', 'slug' => 'website']);
        $plan = $this->plan($location, [
            'name' => 'New buyer 14-day',
            'trigger_type' => ActionPlanTrigger::NewLead,
            'trigger_lead_type' => SaleType::Buyer,
            'trigger_lead_source_id' => $source->id,
        ], [
            'offset_minutes' => 60,
            'note_template' => 'Call {first_name} from {source}.',
        ]);

        Livewire::actingAs($enroller)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'type' => SaleType::Buyer,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
                'agents' => [$agent->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $lead = Lead::query()->where('first_name', 'Ada')->first();
        $task = $lead?->tasks()->first();

        $this->assertNotNull($lead);
        $this->assertNotNull($task);
        $this->assertTrue($lead->agents->contains($agent));
        $this->assertSame($agent->id, $task->user_id);
        $this->assertNotSame($enroller->id, $task->user_id);
        $this->assertSame($plan->id, $task->actionPlanEnrollment?->action_plan_id);
        $this->assertSame('Call Ada from Website.', $task->notes);
        $this->assertSame('2026-12-04 11:00:00', $task->due_at->format('Y-m-d H:i:s'));
        $this->assertFalse($task->needs_admin_assignment);
    }

    public function test_a_new_lead_outside_the_type_or_source_filter_is_not_enrolled(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $status = LeadStatus::factory()->create();
        $website = LeadSource::factory()->create(['name' => 'Website', 'slug' => 'website']);
        $referral = LeadSource::factory()->create(['name' => 'Referral', 'slug' => 'referral']);
        $this->plan($location, [
            'trigger_type' => ActionPlanTrigger::NewLead,
            'trigger_lead_type' => SaleType::Buyer,
            'trigger_lead_source_id' => $website->id,
        ]);

        Livewire::actingAs($agent)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Grace',
                'last_name' => 'Hopper',
                'type' => SaleType::Seller,
                'lead_status_id' => $status->id,
                'lead_source_id' => $website->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        Livewire::actingAs($agent)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'type' => SaleType::Buyer,
                'lead_status_id' => $status->id,
                'lead_source_id' => $referral->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(0, ActionPlanEnrollment::query()->count());
        $this->assertSame(0, Task::query()->whereNotNull('action_plan_enrollment_id')->count());
    }

    public function test_a_new_lead_in_another_office_does_not_start_this_offices_plan(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $agent = User::factory()->for($westside)->create();
        $status = LeadStatus::factory()->create();
        $source = LeadSource::factory()->create();
        $this->plan($downtown, [
            'trigger_type' => ActionPlanTrigger::NewLead,
        ]);

        Livewire::actingAs($agent)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'type' => SaleType::Buyer,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(0, ActionPlanEnrollment::query()->count());
    }

    public function test_a_firm_wide_plan_starts_for_a_new_lead_in_any_office(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $status = LeadStatus::factory()->create();
        $source = LeadSource::factory()->create(['name' => 'Zillow']);
        $plan = ActionPlan::factory()->firmWide()->create([
            'name' => 'Firm welcome',
            'trigger_type' => ActionPlanTrigger::NewLead,
        ]);
        ActionPlanStep::factory()->for($plan, 'plan')->create([
            'note_template' => 'Call {first_name} from {source}.',
        ]);

        Livewire::actingAs($agent)
            ->test(CreateLead::class)
            ->fillForm([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'type' => SaleType::Buyer,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $task = Lead::query()->where('first_name', 'Ada')->first()?->tasks()->first();

        $this->assertNotNull($task);
        $this->assertSame($agent->id, $task->user_id);
        $this->assertSame('Call Ada from Zillow.', $task->notes);
    }

    public function test_moving_a_lead_to_a_status_starts_that_plans_tasks(): void
    {
        $this->travelTo('2026-12-04 10:00:00');

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $newStatus = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $qualified = LeadStatus::factory()->create(['name' => 'Qualified', 'slug' => 'qualified']);
        $lead = Lead::factory()->recycle($location)->create([
            'lead_status_id' => $newStatus->id,
        ]);
        $lead->agents()->attach($agent);
        $this->plan($location, [
            'trigger_type' => ActionPlanTrigger::StatusChange,
            'trigger_lead_status_id' => $qualified->id,
        ], [
            'offset_minutes' => 120,
            'task_type' => TaskType::Email,
        ]);

        Livewire::actingAs($agent)
            ->test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->fillForm([
                'lead_status_id' => $qualified->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $task = $lead->tasks()->first();

        $this->assertNotNull($task);
        $this->assertSame($agent->id, $task->user_id);
        $this->assertSame(TaskType::Email, $task->type);
        $this->assertSame('2026-12-04 12:00:00', $task->due_at->format('Y-m-d H:i:s'));
    }

    public function test_marking_a_lead_lost_deletes_open_plan_tasks_and_keeps_completed_ones(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lost = LeadStatus::factory()->create(['name' => 'Lost', 'slug' => 'lost']);
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($agent);
        $plan = $this->manualPlan($location);
        ActionPlanStep::factory()->for($plan, 'plan')->create([
            'position' => 2,
            'task_type' => TaskType::Email,
            'offset_minutes' => 1440,
            'note_template' => 'Email {first_name} later.',
        ]);
        app(ActionPlanEnroller::class)->enroll($lead, $plan->fresh('steps'), $agent);
        $completed = $lead->tasks()->orderBy('id')->firstOrFail();
        $completed->complete($agent);

        Livewire::actingAs($agent)
            ->test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->fillForm([
                'lead_status_id' => $lost->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(1, $lead->tasks()->count());
        $this->assertNotNull($completed->fresh()?->completed_at);
        $this->assertSame(ActionPlanEndReason::Lost, $lead->actionPlanEnrollments()->first()?->end_reason);
        $this->assertNotNull($lead->actionPlanEnrollments()->first()?->ended_at);
    }

    public function test_creating_a_sale_deletes_open_plan_tasks_and_keeps_completed_ones(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($agent);
        $status = SaleStatus::factory()->create();
        $plan = $this->manualPlan($location);
        ActionPlanStep::factory()->for($plan, 'plan')->create([
            'position' => 2,
            'offset_minutes' => 60,
        ]);
        app(ActionPlanEnroller::class)->enroll($lead, $plan->fresh('steps'), $agent);
        $completed = $lead->tasks()->orderBy('id')->firstOrFail();
        $completed->complete($agent);

        Livewire::actingAs($agent)
            ->test(CreateSale::class)
            ->fillForm([
                'lead_id' => $lead->id,
                'sale_status_id' => $status->id,
                'street_address' => '123 Main St',
                'city' => 'Austin',
                'state' => 'TX',
                'postal_code' => '78701',
                'price' => '450000.00',
                'commission_percentage' => '3.0',
                'agentAssignments' => [
                    [
                        'user_id' => $agent->id,
                        'commission_percent' => 100,
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(1, $lead->tasks()->count());
        $this->assertNotNull($completed->fresh()?->completed_at);
        $this->assertSame(ActionPlanEndReason::Sale, $lead->actionPlanEnrollments()->first()?->end_reason);
    }

    public function test_an_agent_can_enroll_a_lead_and_cannot_enroll_it_twice_until_it_ends(): void
    {
        $location = Location::factory()->create();
        $primary = User::factory()->for($location)->create();
        $enroller = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create(['first_name' => 'Ada']);
        $lead->agents()->attach($primary);
        $plan = $this->manualPlan($location, 'New buyer 14-day');

        Livewire::actingAs($enroller)
            ->test(ListLeads::class)
            ->callTableAction('enrollInPlan', $lead, data: [
                'action_plan_id' => $plan->id,
            ])
            ->assertHasNoTableActionErrors();

        $task = $lead->tasks()->first();

        $this->assertNotNull($task);
        $this->assertSame($primary->id, $task->user_id);
        $this->assertSame(1, ActionPlanEnrollment::query()->count());

        Livewire::actingAs($enroller)
            ->test(ListLeads::class)
            ->callTableAction('enrollInPlan', $lead, data: [
                'action_plan_id' => $plan->id,
            ])
            ->assertHasTableActionErrors(['action_plan_id']);

        $this->assertSame(1, ActionPlanEnrollment::query()->count());
        $this->assertSame(1, $lead->tasks()->count());
    }

    public function test_an_agent_cannot_enroll_a_lead_they_cannot_update(): void
    {
        $agent = User::factory()->create();
        $lead = Lead::factory()->create();
        $plan = $this->manualPlan($lead->office);

        $this->assertFalse($agent->can('update', $lead));

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->assertCanNotSeeTableRecords([$lead]);

        $this->assertSame(0, ActionPlanEnrollment::query()->count());
    }

    public function test_a_broker_can_enroll_a_lead_in_any_office(): void
    {
        $broker = User::factory()->broker()->create();
        $lead = Lead::factory()->create();
        $plan = $this->manualPlan($lead->office);

        Livewire::actingAs($broker)
            ->test(ListLeads::class)
            ->callTableAction('enrollInPlan', $lead, data: [
                'action_plan_id' => $plan->id,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(1, $lead->actionPlanEnrollments()->count());
    }

    public function test_agent_cannot_enroll_a_teammates_lead_when_the_office_limits_leads(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($teammate);
        $plan = $this->manualPlan($location);

        $this->assertFalse($agent->can('update', $lead));

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->assertCanNotSeeTableRecords([$lead]);

        $this->assertSame(0, $lead->actionPlanEnrollments()->count());
        $this->assertNotNull($plan->id);
    }

    public function test_office_manager_can_enroll_an_unassigned_lead_when_agents_are_limited(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $plan = $this->manualPlan($location);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callTableAction('enrollInPlan', $lead, data: [
                'action_plan_id' => $plan->id,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(1, $lead->actionPlanEnrollments()->count());
    }

    public function test_an_office_manager_can_enroll_a_lead_in_their_office(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $plan = $this->manualPlan($location);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callTableAction('enrollInPlan', $lead, data: [
                'action_plan_id' => $plan->id,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(1, $lead->actionPlanEnrollments()->count());
    }

    public function test_removing_a_lead_allows_a_later_enrollment(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($agent);
        $plan = $this->manualPlan($location);

        $enroller = app(ActionPlanEnroller::class);
        $enroller->enroll($lead, $plan, $agent);
        $first = $lead->actionPlanEnrollments()->firstOrFail();

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableAction('removeFromPlan', $lead, data: [
                'action_plan_enrollment_id' => $first->id,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(0, $lead->tasks()->open()->count());
        $this->assertSame(ActionPlanEndReason::Manual, $first->fresh()?->end_reason);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableAction('enrollInPlan', $lead, data: [
                'action_plan_id' => $plan->id,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(2, $lead->actionPlanEnrollments()->count());
        $this->assertSame(1, $lead->activeActionPlanEnrollments()->count());
        $this->assertSame(1, $lead->tasks()->open()->count());
    }

    public function test_an_agent_can_bulk_enroll_leads_and_skip_one_already_on_the_plan(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $first = Lead::factory()->recycle($location)->create();
        $second = Lead::factory()->recycle($location)->create();
        $first->agents()->attach($agent);
        $second->agents()->attach($agent);
        $plan = $this->manualPlan($location);
        app(ActionPlanEnroller::class)->enroll($first, $plan, $agent);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableBulkAction('bulkEnrollInPlan', [$first, $second], data: [
                'action_plan_id' => $plan->id,
            ])
            ->assertHasNoTableBulkActionErrors();

        $this->assertSame(1, $first->actionPlanEnrollments()->count());
        $this->assertSame(1, $second->actionPlanEnrollments()->count());
        $this->assertSame($agent->id, $second->tasks()->first()?->user_id);
    }

    public function test_enrolling_a_lead_with_no_agent_assigns_the_enroller(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $plan = $this->manualPlan($location);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableAction('enrollInPlan', $lead, data: [
                'action_plan_id' => $plan->id,
            ])
            ->assertHasNoTableActionErrors();

        $task = $lead->tasks()->first();

        $this->assertNotNull($task);
        $this->assertSame($agent->id, $task->user_id);
        $this->assertFalse($task->needs_admin_assignment);
    }

    public function test_a_plan_task_with_no_agent_and_no_enroller_is_flagged_for_an_admin(): void
    {
        $location = Location::factory()->create();
        $lead = Lead::factory()->recycle($location)->create();
        $plan = $this->manualPlan($location);

        app(ActionPlanEnroller::class)->enroll($lead, $plan);

        $task = $lead->tasks()->first();

        $this->assertNotNull($task);
        $this->assertNull($task->user_id);
        $this->assertTrue($task->needs_admin_assignment);
    }

    public function test_an_inactive_plan_cannot_be_enrolled(): void
    {
        $location = Location::factory()->create();
        $lead = Lead::factory()->recycle($location)->create();
        $plan = $this->manualPlan($location);
        $plan->update(['is_active' => false]);
        $exception = null;

        try {
            app(ActionPlanEnroller::class)->enroll($lead, $plan->fresh());
        } catch (ValidationException $caught) {
            $exception = $caught;
        }

        $this->assertInstanceOf(ValidationException::class, $exception);
        $this->assertSame('Choose an active plan for this lead\'s office.', $exception->errors()['action_plan_id'][0]);
        $this->assertSame(0, Task::query()->count());
    }

    public function test_intake_round_robin_assigns_plan_tasks_to_the_claimed_agent(): void
    {
        $this->travelTo('2026-12-04 15:00:00');

        [$endpoint, $secret, $agent, $source] = $this->readyEndpoint();
        $plan = $this->plan($agent->location, [
            'name' => 'New buyer 14-day',
            'trigger_type' => ActionPlanTrigger::NewLead,
            'trigger_lead_type' => SaleType::Buyer,
            'trigger_lead_source_id' => $source->id,
        ], [
            'offset_minutes' => 60,
            'note_template' => 'Call {first_name} from {source}.',
        ]);

        $this->postJson(route('intake.store', $endpoint), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'type' => 'buyer',
        ], [
            'Authorization' => 'Bearer '.$secret,
        ])->assertAccepted();

        $lead = Lead::query()->where('email', 'ada@example.com')->first();
        $planTask = $lead?->tasks()->whereNotNull('action_plan_enrollment_id')->first();

        $this->assertNotNull($lead);
        $this->assertTrue($lead->agents->contains($agent));
        $this->assertNotNull($planTask);
        $this->assertSame($agent->id, $planTask->user_id);
        $this->assertFalse($planTask->needs_admin_assignment);
        $this->assertSame($plan->id, $planTask->actionPlanEnrollment?->action_plan_id);
        $this->assertSame('Call Ada from Website.', $planTask->notes);
        $this->assertSame('2026-12-04 16:00:00', $planTask->due_at->format('Y-m-d H:i:s'));
        $this->assertSame('Call new lead', $lead->tasks()->where('notes', 'Call new lead')->first()?->notes);
    }

    public function test_intake_with_nobody_to_assign_flags_the_plan_task(): void
    {
        [$endpoint, $secret, $agent, $source] = $this->readyEndpoint();
        $endpoint->routingPool->agents()->sync([]);
        $this->plan($agent->location, [
            'trigger_type' => ActionPlanTrigger::NewLead,
            'trigger_lead_source_id' => $source->id,
        ]);

        $this->postJson(route('intake.store', $endpoint), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
        ], [
            'Authorization' => 'Bearer '.$secret,
        ])->assertAccepted();

        $lead = Lead::query()->firstOrFail();
        $task = $lead->tasks()->first();

        $this->assertSame(0, $lead->agents()->count());
        $this->assertNotNull($task);
        $this->assertNull($task->user_id);
        $this->assertTrue($task->needs_admin_assignment);
        $this->assertSame(1, $lead->tasks()->count());
    }

    public function test_plan_tasks_show_a_badge_and_keep_the_truncated_notes_column(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
        ]);
        $lead->agents()->attach($agent);
        $plan = $this->manualPlan($location, 'New buyer 14-day');
        $plan->steps()->update([
            'note_template' => 'Call {first_name} about the weekend showing. UNIQUE-PLAN-NOTE-TAIL',
        ]);
        app(ActionPlanEnroller::class)->enroll($lead, $plan->fresh('steps'), $agent);
        $task = $lead->tasks()->firstOrFail();

        Livewire::actingAs($agent)
            ->test(MyTasksTable::class)
            ->assertSee('Plan: New buyer 14-day')
            ->assertSee('Call Ada about the weekend')
            ->assertDontSee('UNIQUE-PLAN-NOTE-TAIL')
            ->mountAction(TestAction::make('viewNotes')->table($task))
            ->assertMountedActionModalSee('UNIQUE-PLAN-NOTE-TAIL')
            ->assertMountedActionModalSee('Call Ada about the weekend showing.');

        Livewire::actingAs($agent)
            ->test(MyTasksTable::class, ['dueThroughToday' => true])
            ->assertSee('Due today')
            ->assertSee('Plan: New buyer 14-day');

        Livewire::actingAs($agent)
            ->test(TasksRelationManager::class, [
                'ownerRecord' => $lead,
                'pageClass' => EditLead::class,
            ])
            ->assertSee('Plan: New buyer 14-day')
            ->assertSee('Call Ada about the weekend')
            ->assertDontSee('UNIQUE-PLAN-NOTE-TAIL');

        $this->actingAs($agent)
            ->get(Today::getUrl(isAbsolute: false))
            ->assertOk()
            ->assertSee('Plan: New buyer 14-day');
    }

    public function test_a_due_plan_task_uses_the_existing_reminder_command(): void
    {
        $this->travelTo('2026-12-04 12:00:00');
        Notification::fake();

        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create([
            'receives_task_reminder_emails' => true,
        ]);
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($agent);
        $unassignedLead = Lead::factory()->recycle($location)->create();
        $plan = $this->manualPlan($location);
        app(ActionPlanEnroller::class)->enroll($lead, $plan, $agent);
        app(ActionPlanEnroller::class)->enroll($unassignedLead, $plan);

        $this->artisan('tasks:send-due-reminders')->assertSuccessful();

        Notification::assertSentToTimes($agent, TaskDueNotification::class, 1);
        $this->assertNotNull($lead->tasks()->first()?->reminder_sent_at);
        $this->assertNull($unassignedLead->tasks()->first()?->reminder_sent_at);
    }

    /**
     * @param  array<string, mixed>  $planAttributes
     * @param  array<string, mixed>  $stepAttributes
     */
    private function plan(Location $location, array $planAttributes = [], array $stepAttributes = []): ActionPlan
    {
        $plan = ActionPlan::factory()->create([
            'location_id' => $location->id,
            'name' => 'New buyer 14-day',
            'is_active' => true,
            ...$planAttributes,
        ]);
        ActionPlanStep::factory()->for($plan, 'plan')->create([
            'position' => 1,
            'task_type' => TaskType::Call,
            'offset_minutes' => 0,
            'note_template' => 'Call {first_name} from {source}.',
            ...$stepAttributes,
        ]);

        return $plan;
    }

    private function manualPlan(Location $location, string $name = 'Manual plan'): ActionPlan
    {
        $status = LeadStatus::factory()->create();

        return $this->plan($location, [
            'name' => $name,
            'trigger_type' => ActionPlanTrigger::StatusChange,
            'trigger_lead_status_id' => $status->id,
        ]);
    }

    /**
     * @return array{0: IntakeEndpoint, 1: string, 2: User, 3: LeadSource}
     */
    private function readyEndpoint(): array
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $secret = 'intake-secret';
        $source = LeadSource::factory()->create([
            'name' => 'Website',
            'slug' => 'website',
        ]);
        LeadStatus::factory()->create([
            'name' => 'New',
            'slug' => 'new',
        ]);
        $endpoint = IntakeEndpoint::factory()->withSecret($secret)->create([
            'location_id' => $location->id,
            'lead_source_id' => $source->id,
            'name' => 'Website form',
        ]);
        $pool = RoutingPool::factory()->create([
            'intake_endpoint_id' => $endpoint->id,
        ]);
        $pool->agents()->sync([$agent->id]);

        return [$endpoint, $secret, $agent, $source];
    }
}
