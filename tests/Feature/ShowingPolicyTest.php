<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Location;
use App\Models\Sale;
use App\Models\Showing;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ShowingPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_an_agent_can_log_a_showing_on_a_lead_they_can_update(): void
    {
        $location = Location::factory()->create();
        $agent = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create([
            'location' => '14 Oak Street',
        ]);

        $this->actingAs($agent);

        $showing = Showing::factory()->for($lead)->create([
            'user_id' => $agent->id,
            'address' => null,
            'notes' => 'Front porch.',
        ]);

        $this->assertTrue($agent->can('view', $showing));
        $this->assertTrue($agent->can('update', $showing));
        $this->assertSame('14 Oak Street', $showing->fresh()->address);
    }

    public function test_an_agent_cannot_view_a_showing_on_a_lead_outside_their_office(): void
    {
        $miami = Location::factory()->create();
        $boston = Location::factory()->create();
        $agent = User::factory()->for($miami)->create();
        $lead = Lead::factory()->recycle($boston)->create();
        $showing = Showing::factory()->for($lead)->create();

        $this->assertFalse($agent->can('view', $showing));
        $this->assertFalse($agent->can('update', $showing));
        $this->assertFalse($agent->can('delete', $showing));
        $this->assertTrue(Showing::query()->visibleTo($agent)->whereKey($showing->id)->doesntExist());
    }

    public function test_an_agent_limited_to_assigned_leads_cannot_view_a_teammates_showing(): void
    {
        $location = Location::factory()->agentsSeeOwnLeadsOnly()->create();
        $agent = User::factory()->for($location)->create();
        $teammate = User::factory()->for($location)->create();
        $lead = Lead::factory()->recycle($location)->create();
        $lead->agents()->attach($teammate);
        $showing = Showing::factory()->for($lead)->create([
            'user_id' => $teammate->id,
        ]);

        $this->assertFalse($agent->can('view', $showing));
        $this->assertTrue(Showing::query()->visibleTo($agent)->whereKey($showing->id)->doesntExist());
    }

    public function test_a_showing_rejects_a_sale_from_another_lead(): void
    {
        $lead = Lead::factory()->create();
        $otherLead = Lead::factory()->create();
        $sale = Sale::factory()->withoutAgents()->for($otherLead)->create();

        $this->expectException(ValidationException::class);

        Showing::factory()->for($lead)->create([
            'sale_id' => $sale->id,
        ]);
    }
}
