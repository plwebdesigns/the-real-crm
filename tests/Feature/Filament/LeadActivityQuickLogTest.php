<?php

namespace Tests\Feature\Filament;

use App\Enums\LeadActivityType;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Widgets\AssignedLeadsTable;
use App\Models\Lead;
use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LeadActivityQuickLogTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_agent_can_log_activity_from_the_leads_list(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $otherAgent = User::factory()->for($location)->create();
        $lead = $this->assignLead(Lead::factory()->recycle($location)->create(), $agent);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableAction('logActivity', $lead, data: [
                'type' => LeadActivityType::Text->value,
                'body' => 'Sent a showing reminder.',
                'happened_at' => '2026-09-21 10:15:00',
                'user_id' => $otherAgent->id,
            ])
            ->assertHasNoTableActionErrors();

        $activity = $lead->activities()->first();

        $this->assertNotNull($activity);
        $this->assertSame($agent->id, $activity->user_id);
        $this->assertSame(LeadActivityType::Text, $activity->type);
        $this->assertSame('Sent a showing reminder.', $activity->body);
        $this->assertSame('2026-09-21 10:15:00', $activity->happened_at->toDateTimeString());
    }

    public function test_list_log_activity_requires_type_body_and_when_it_happened(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = $this->assignLead(Lead::factory()->recycle($location)->create(), $agent);

        Livewire::actingAs($agent)
            ->test(ListLeads::class)
            ->callTableAction('logActivity', $lead, data: [
                'type' => null,
                'body' => null,
                'happened_at' => null,
            ])
            ->assertHasTableActionErrors([
                'type' => 'required',
                'body' => 'required',
                'happened_at' => 'required',
            ]);

        $this->assertSame(0, $lead->activities()->count());
    }

    public function test_agent_can_log_activity_from_my_leads(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = $this->assignLead(Lead::factory()->recycle($location)->create(), $agent);

        Livewire::actingAs($agent)
            ->test(AssignedLeadsTable::class)
            ->callTableAction('logActivity', $lead, data: [
                'type' => LeadActivityType::Note->value,
                'body' => 'Prefers evening calls.',
                'happened_at' => '2026-09-22 18:00:00',
            ])
            ->assertHasNoTableActionErrors();

        $activity = $lead->activities()->first();

        $this->assertNotNull($activity);
        $this->assertSame($agent->id, $activity->user_id);
        $this->assertSame(LeadActivityType::Note, $activity->type);
        $this->assertSame('Prefers evening calls.', $activity->body);
        $this->assertSame('2026-09-22 18:00:00', $activity->happened_at->toDateTimeString());
    }

    private function assignLead(Lead $lead, User $agent): Lead
    {
        $lead->agents()->attach($agent);

        return $lead;
    }
}
