<?php

namespace Tests\Feature\Filament;

use App\Enums\ActionPlanTrigger;
use App\Enums\SaleType;
use App\Enums\TaskType;
use App\Filament\Resources\ActionPlans\ActionPlanResource;
use App\Filament\Resources\ActionPlans\Pages\CreateActionPlan;
use App\Filament\Resources\ActionPlans\Pages\EditActionPlan;
use App\Filament\Resources\ActionPlans\Pages\ListActionPlans;
use App\Models\ActionPlan;
use App\Models\ActionPlanStep;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use App\Support\ActionPlanEnroller;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ActionPlanResourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_office_admin_can_create_a_plan_for_their_office(): void
    {
        $admin = User::factory()->admin()->create();
        $otherOffice = Location::factory()->create();
        $status = LeadStatus::factory()->create([
            'name' => 'Qualified',
            'slug' => 'qualified',
        ]);

        Livewire::actingAs($admin)
            ->test(CreateActionPlan::class)
            ->fillForm([
                'name' => 'New buyer 14-day',
                'location_id' => $otherOffice->id,
                'trigger_type' => ActionPlanTrigger::StatusChange->value,
                'trigger_lead_status_id' => $status->id,
                'trigger_lead_type' => SaleType::Buyer->value,
                'is_active' => true,
                'steps' => [
                    [
                        'task_type' => TaskType::Call->value,
                        'offset_amount' => 2,
                        'offset_unit' => 'hours',
                        'note_template' => 'Call {first_name} from {source}.',
                    ],
                    [
                        'task_type' => TaskType::Email->value,
                        'offset_amount' => 3,
                        'offset_unit' => 'days',
                        'note_template' => 'Email {first_name}.',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $plan = ActionPlan::query()->where('name', 'New buyer 14-day')->first();

        $this->assertNotNull($plan);
        $this->assertSame($admin->location_id, $plan->location_id);
        $this->assertSame(ActionPlanTrigger::StatusChange, $plan->trigger_type);
        $this->assertSame($status->id, $plan->trigger_lead_status_id);
        $this->assertSame(SaleType::Buyer, $plan->trigger_lead_type);
        $this->assertTrue($plan->is_active);
        $this->assertSame([120, 3 * 1440], $plan->steps()->orderBy('position')->pluck('offset_minutes')->all());
        $this->assertSame([1, 2], $plan->steps()->orderBy('position')->pluck('position')->all());
    }

    public function test_super_admin_can_create_a_firm_wide_plan(): void
    {
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)
            ->test(CreateActionPlan::class)
            ->fillForm([
                'name' => 'Every office welcome',
                'location_id' => null,
                'trigger_type' => ActionPlanTrigger::NewLead->value,
                'is_active' => true,
                'steps' => [
                    [
                        'task_type' => TaskType::Text->value,
                        'offset_amount' => 30,
                        'offset_unit' => 'minutes',
                        'note_template' => 'Text {first_name}.',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $plan = ActionPlan::query()->where('name', 'Every office welcome')->first();

        $this->assertNotNull($plan);
        $this->assertNull($plan->location_id);
        $this->assertSame(30, $plan->steps()->first()?->offset_minutes);
    }

    public function test_office_admin_cannot_see_another_offices_plan_or_a_firm_wide_plan(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $own = ActionPlan::factory()->create([
            'location_id' => $location->id,
            'name' => 'Downtown follow-up',
        ]);
        $other = ActionPlan::factory()->create([
            'name' => 'Westside follow-up',
        ]);
        $firmWide = ActionPlan::factory()->firmWide()->create([
            'name' => 'Firm follow-up',
        ]);

        Livewire::actingAs($admin)
            ->test(ListActionPlans::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$other, $firmWide]);

        $this->actingAs($admin)
            ->get(ActionPlanResource::getUrl('edit', ['record' => $other], isAbsolute: false))
            ->assertNotFound();

        $this->actingAs($admin)
            ->get(ActionPlanResource::getUrl('edit', ['record' => $firmWide], isAbsolute: false))
            ->assertNotFound();
    }

    public function test_agent_cannot_open_action_plans(): void
    {
        $agent = User::factory()->create();

        $this->actingAs($agent)
            ->get(ActionPlanResource::getUrl(isAbsolute: false))
            ->assertForbidden();
    }

    public function test_editing_a_plan_does_not_rewrite_tasks_already_generated(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create([
            'first_name' => 'Ada',
        ]);
        $lead->agents()->attach($agent);
        $plan = ActionPlan::factory()->create([
            'location_id' => $location->id,
            'name' => 'New buyer 14-day',
            'trigger_type' => ActionPlanTrigger::StatusChange,
            'trigger_lead_status_id' => LeadStatus::factory(),
        ]);
        ActionPlanStep::factory()->for($plan, 'plan')->create([
            'position' => 1,
            'offset_minutes' => 60,
            'note_template' => 'Call {first_name} from {source}.',
        ]);
        app(ActionPlanEnroller::class)->enroll($lead, $plan, $admin);
        $task = $lead->tasks()->firstOrFail();
        $originalNotes = $task->notes;
        $originalDueAt = $task->due_at->toDateTimeString();

        Livewire::actingAs($admin)
            ->test(EditActionPlan::class, ['record' => $plan->getRouteKey()])
            ->fillForm([
                'steps' => [
                    [
                        'task_type' => TaskType::Email->value,
                        'offset_amount' => 9,
                        'offset_unit' => 'days',
                        'note_template' => 'A rewritten template for {first_name}.',
                    ],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $task->refresh();

        $this->assertSame($originalNotes, $task->notes);
        $this->assertSame($originalDueAt, $task->due_at->toDateTimeString());
        $this->assertSame(TaskType::Call, $task->type);
        $this->assertSame(1, $lead->tasks()->count());
    }

    public function test_turning_a_plan_off_deletes_open_tasks_and_keeps_completed_ones(): void
    {
        $location = Location::factory()->create();
        $admin = User::factory()->admin()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($admin);
        $plan = ActionPlan::factory()->create([
            'location_id' => $location->id,
            'name' => 'New buyer 14-day',
        ]);
        ActionPlanStep::factory()->for($plan, 'plan')->create(['position' => 1]);
        ActionPlanStep::factory()->for($plan, 'plan')->create([
            'position' => 2,
            'task_type' => TaskType::Email,
            'offset_minutes' => 1440,
        ]);
        app(ActionPlanEnroller::class)->enroll($lead, $plan, $admin);
        $completed = $lead->tasks()->orderBy('id')->firstOrFail();
        $completed->complete($admin);

        Livewire::actingAs($admin)
            ->test(EditActionPlan::class, ['record' => $plan->getRouteKey()])
            ->fillForm([
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($plan->fresh()->is_active);
        $this->assertNotNull($completed->fresh());
        $this->assertSame(1, $lead->tasks()->count());
        $this->assertSame(0, $lead->tasks()->open()->count());
        $this->assertSame('deactivated', $lead->actionPlanEnrollments()->first()?->end_reason?->value);
    }
}
