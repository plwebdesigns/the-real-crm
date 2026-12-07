<?php

namespace Tests\Feature\Filament;

use App\Enums\ActionPlanTrigger;
use App\Enums\LeadActivityType;
use App\Enums\TaskType;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Models\ActionPlan;
use App\Models\ActionPlanStep;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use App\Notifications\NewLeadAssigned;
use App\Support\ActionPlanEnroller;
use App\Support\LeadBulkChange;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class LeadBulkActionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_agent_changes_status_for_an_assigned_lead_and_skips_one_they_cannot_update(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $current = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $qualified = LeadStatus::factory()->create(['name' => 'Qualified', 'slug' => 'qualified']);
        $source = LeadSource::factory()->create();
        [$mine, $theirs] = app(ActionPlanEnroller::class)->withoutAutomaticEnrollment(function () use ($location, $current, $source, $agent, $teammate): array {
            $mine = Lead::factory()->create([
                'location_id' => $location->id,
                'lead_status_id' => $current->id,
                'lead_source_id' => $source->id,
            ]);
            $theirs = Lead::factory()->create([
                'location_id' => $location->id,
                'lead_status_id' => $current->id,
                'lead_source_id' => $source->id,
            ]);
            $mine->agents()->attach($agent);
            $theirs->agents()->attach($teammate);

            return [$mine, $theirs];
        });
        $plan = ActionPlan::factory()->create([
            'location_id' => $location->id,
            'trigger_type' => ActionPlanTrigger::StatusChange,
            'trigger_lead_status_id' => $qualified->id,
        ]);
        ActionPlanStep::factory()->for($plan, 'plan')->create([
            'task_type' => TaskType::Call,
            'offset_minutes' => 0,
        ]);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableBulkAction('changeStatus', [$mine, $theirs], data: [
                'lead_status_id' => $qualified->id,
            ])
            ->assertHasNoTableBulkActionErrors();

        $this->assertBulkNotification('Updated 1 lead.', '1 lead was skipped.');

        $this->assertSame($qualified->id, $mine->fresh()->lead_status_id);
        $this->assertSame($current->id, $theirs->fresh()->lead_status_id);
        $this->assertSame(1, $mine->actionPlanEnrollments()->count());
        $this->assertSame(0, $theirs->actionPlanEnrollments()->count());
        $this->assertNotNull($mine->tasks()->first());
        $this->assertSame(0, $theirs->tasks()->count());

        $note = $mine->activities()->first();
        $this->assertNotNull($note);
        $this->assertSame(LeadActivityType::Note, $note->type);
        $this->assertSame($agent->id, $note->user_id);
        $this->assertSame("{$agent->name} changed the status from New to Qualified.", $note->body);
        $this->assertSame(1, $mine->activities()->count());
        $this->assertSame(0, $theirs->activities()->count());
    }

    public function test_select_all_modal_subtracts_deselected_leads(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $leads = Lead::factory()->count(3)->recycle($location)->create();

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->set('isTrackingDeselectedTableRecords', true)
            ->set('deselectedTableRecords', [(string) $leads->first()->getKey()])
            ->mountTableBulkAction('changeStatus', [])
            ->assertMountedActionModalSee('This changes the status of 2 selected leads.');
    }

    public function test_change_status_modal_counts_the_selected_leads(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $first = Lead::factory()->recycle($location)->create();
        $second = Lead::factory()->recycle($location)->create();

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->mountTableBulkAction('changeStatus', [$first, $second])
            ->assertMountedActionModalSee('This changes the status of 2 selected leads.');
    }

    public function test_bulk_status_change_does_not_note_or_enroll_a_lead_already_on_that_status(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $qualified = LeadStatus::factory()->create(['name' => 'Qualified', 'slug' => 'qualified']);
        $lead = app(ActionPlanEnroller::class)->withoutAutomaticEnrollment(function () use ($location, $qualified): Lead {
            return Lead::factory()->recycle($location)->create([
                'lead_status_id' => $qualified->id,
            ]);
        });
        $plan = ActionPlan::factory()->create([
            'location_id' => $location->id,
            'trigger_type' => ActionPlanTrigger::StatusChange,
            'trigger_lead_status_id' => $qualified->id,
        ]);
        ActionPlanStep::factory()->for($plan, 'plan')->create();

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callTableBulkAction('changeStatus', [$lead], data: [
                'lead_status_id' => $qualified->id,
            ])
            ->assertHasNoTableBulkActionErrors();

        $this->assertBulkNotification('Updated 0 leads.', '1 lead was skipped.');
        $this->assertSame(0, $lead->activities()->count());
        $this->assertSame(0, $lead->actionPlanEnrollments()->count());
    }

    public function test_agent_changes_source_and_logs_a_note_without_starting_a_status_plan(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $status = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $from = LeadSource::factory()->create(['name' => 'Zillow', 'slug' => 'zillow']);
        $to = LeadSource::factory()->create(['name' => 'Website', 'slug' => 'website']);
        [$mine, $theirs] = app(ActionPlanEnroller::class)->withoutAutomaticEnrollment(function () use ($location, $status, $from, $agent, $teammate): array {
            $mine = Lead::factory()->create([
                'location_id' => $location->id,
                'lead_status_id' => $status->id,
                'lead_source_id' => $from->id,
            ]);
            $theirs = Lead::factory()->create([
                'location_id' => $location->id,
                'lead_status_id' => $status->id,
                'lead_source_id' => $from->id,
            ]);
            $mine->agents()->attach($agent);
            $theirs->agents()->attach($teammate);

            return [$mine, $theirs];
        });
        $plan = ActionPlan::factory()->create([
            'location_id' => $location->id,
            'trigger_type' => ActionPlanTrigger::StatusChange,
            'trigger_lead_status_id' => $status->id,
        ]);
        ActionPlanStep::factory()->for($plan, 'plan')->create();

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableBulkAction('changeSource', [$mine, $theirs], data: [
                'lead_source_id' => $to->id,
            ])
            ->assertHasNoTableBulkActionErrors();

        $this->assertBulkNotification('Updated 1 lead.', '1 lead was skipped.');
        $this->assertSame($to->id, $mine->fresh()->lead_source_id);
        $this->assertSame($from->id, $theirs->fresh()->lead_source_id);
        $this->assertSame(0, $mine->actionPlanEnrollments()->count());
        $this->assertSame("{$agent->name} changed the source from Zillow to Website.", $mine->activities()->first()?->body);
        $this->assertSame(0, $theirs->activities()->count());
    }

    public function test_office_manager_cannot_change_a_lead_in_another_office(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $current = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $next = LeadStatus::factory()->create(['name' => 'Qualified', 'slug' => 'qualified']);
        $local = Lead::factory()->recycle($downtown)->create(['lead_status_id' => $current->id]);
        $other = Lead::factory()->recycle($westside)->create(['lead_status_id' => $current->id]);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callTableBulkAction('changeStatus', [$local, $other], data: [
                'lead_status_id' => $next->id,
            ])
            ->assertHasNoTableBulkActionErrors();

        $this->assertBulkNotification('Updated 1 lead.', '1 lead was skipped.');
        $this->assertSame($next->id, $local->fresh()->lead_status_id);
        $this->assertSame($current->id, $other->fresh()->lead_status_id);
        $this->assertSame(0, $other->activities()->count());
    }

    public function test_agent_cannot_run_assign_agents(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $other = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($agent);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->assertTableBulkActionHidden('assignAgents');

        app(LeadBulkChange::class)->assignAgents(
            new Collection([$lead->fresh()]),
            $agent,
            'replace',
            [$other->id],
            1,
        );

        $this->assertSame([$agent->id], $lead->agents()->pluck('users.id')->all());
        $this->assertSame(0, $lead->activities()->count());
    }

    public function test_office_manager_can_replace_agents_without_notifying_them(): void
    {
        Notification::fake();

        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $current = User::factory()->for($location)->create(['name' => 'Current Agent']);
        $replacement = User::factory()->for($location)->create(['name' => 'Replacement Agent']);
        $lead = Lead::factory()->recycle($location)->create(['assigned_at' => now()]);
        $lead->agents()->attach($current);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callTableBulkAction('assignAgents', [$lead], data: [
                'mode' => 'replace',
                'agent_ids' => [$replacement->id],
            ])
            ->assertNotified('Updated 1 lead.');

        $this->assertSame([$replacement->id], $lead->agents()->pluck('users.id')->all());
        $this->assertSame(
            "{$manager->name} replaced the assigned agents with Replacement Agent.",
            $lead->activities()->first()?->body,
        );
        $this->assertSame(1, $lead->activities()->count());
        Notification::assertNotSentTo($replacement, NewLeadAssigned::class);
        Notification::assertNotSentTo($current, NewLeadAssigned::class);
    }

    public function test_office_manager_can_add_an_agent_without_removing_the_current_one(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $current = User::factory()->for($location)->create(['name' => 'Current Agent']);
        $added = User::factory()->for($location)->create(['name' => 'Added Agent']);
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($current);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callTableBulkAction('assignAgents', [$lead], data: [
                'mode' => 'add',
                'agent_ids' => [$added->id],
            ])
            ->assertNotified('Updated 1 lead.');

        $this->assertEqualsCanonicalizing(
            [$current->id, $added->id],
            $lead->agents()->pluck('users.id')->all(),
        );
        $this->assertSame(
            "{$manager->name} added Added Agent to the assigned agents.",
            $lead->activities()->first()?->body,
        );
        $this->assertNotNull($lead->fresh()->assigned_at);
    }

    public function test_replacing_agents_with_the_same_people_does_not_write_a_note(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($agent);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callTableBulkAction('assignAgents', [$lead], data: [
                'mode' => 'replace',
                'agent_ids' => [$agent->id],
            ])
            ->assertNotified('Updated 0 leads.');

        $this->assertSame([$agent->id], $lead->agents()->pluck('users.id')->all());
        $this->assertSame(0, $lead->activities()->count());
    }

    public function test_office_manager_cannot_assign_someone_outside_the_office(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $local = User::factory()->for($downtown)->create(['name' => 'Downtown Dana']);
        $outsider = User::factory()->for($westside)->create(['name' => 'Westside Wes']);
        $broker = User::factory()->broker()->create(['name' => 'Broker Bea']);
        $deactivated = User::factory()->for($downtown)->deactivated()->create(['name' => 'Paused Pat']);
        $superAdmin = User::factory()->superAdmin()->create(['name' => 'Super Sue']);
        $lead = Lead::factory()->recycle($downtown)->create();
        $lead->agents()->attach($local);

        $this->actingAs($manager);
        $options = LeadBulkChange::agentOptions();

        $this->assertArrayHasKey($local->id, $options);
        $this->assertArrayHasKey($broker->id, $options);
        $this->assertArrayNotHasKey($outsider->id, $options);
        $this->assertArrayNotHasKey($deactivated->id, $options);
        $this->assertArrayNotHasKey($superAdmin->id, $options);
        $this->assertArrayNotHasKey($manager->id, $options);

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callTableBulkAction('assignAgents', [$lead], data: [
                'mode' => 'replace',
                'agent_ids' => [$outsider->id, $superAdmin->id, $deactivated->id],
            ])
            ->assertHasTableBulkActionErrors([
                'agent_ids.0' => 'The selected agents is invalid.',
            ]);

        $this->assertSame([$local->id], $lead->agents()->pluck('users.id')->all());
        $this->assertSame(0, $lead->activities()->count());
    }

    public function test_broker_replace_drops_an_agent_from_another_office(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $broker = User::factory()->broker()->create();
        $current = User::factory()->for($downtown)->create(['name' => 'Downtown Dana']);
        $next = User::factory()->for($downtown)->create(['name' => 'Downtown Drew']);
        $outsider = User::factory()->for($westside)->create(['name' => 'Westside Wes']);
        $lead = Lead::factory()->recycle($downtown)->create();
        $lead->agents()->attach($current);

        Livewire::actingAs($broker)
            ->test(ListLeads::class)
            ->callTableBulkAction('assignAgents', [$lead], data: [
                'mode' => 'replace',
                'agent_ids' => [$next->id, $outsider->id],
            ])
            ->assertNotified('Updated 1 lead.');

        $this->assertSame([$next->id], $lead->agents()->pluck('users.id')->all());
        $this->assertSame(
            "{$broker->name} replaced the assigned agents with Downtown Drew.",
            $lead->activities()->first()?->body,
        );
    }

    public function test_bulk_action_refuses_more_than_200_leads(): void
    {
        $location = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $current = LeadStatus::factory()->create(['name' => 'New', 'slug' => 'new']);
        $next = LeadStatus::factory()->create(['name' => 'Qualified', 'slug' => 'qualified']);
        $source = LeadSource::factory()->create();

        app(ActionPlanEnroller::class)->withoutAutomaticEnrollment(function () use ($location, $current, $source): void {
            Lead::factory()->count(201)->create([
                'location_id' => $location->id,
                'lead_status_id' => $current->id,
                'lead_source_id' => $source->id,
            ]);
        });

        $ids = Lead::query()->pluck('id')->all();

        Livewire::actingAs($manager)
            ->test(ListLeads::class)
            ->callTableBulkAction('changeStatus', $ids, data: [
                'lead_status_id' => $next->id,
            ])
            ->assertNotified('Select 200 leads or fewer.');

        $this->assertSame(0, Lead::query()->where('lead_status_id', $next->id)->count());
        $this->assertSame(201, Lead::query()->where('lead_status_id', $current->id)->count());
        $this->assertSame(0, Lead::query()->has('activities')->count());
    }

    private function assertBulkNotification(string $title, ?string $body = null): void
    {
        $component = new Notifications;
        $component->mount();

        $notification = $component->notifications->first(
            fn (FilamentNotification $notification): bool => $notification->getTitle() === $title,
        );

        $this->assertNotNull($notification, "Notification [{$title}] was not sent.");

        if ($body !== null) {
            $this->assertSame($body, $notification->getBody());
        }
    }
}
