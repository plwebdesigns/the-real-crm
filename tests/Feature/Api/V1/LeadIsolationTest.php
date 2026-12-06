<?php

namespace Tests\Feature\Api\V1;

use App\Models\Lead;
use App\Models\Location;
use App\Models\Sale;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class LeadIsolationTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_agent_with_own_leads_omits_teammates_and_returns_404_for_their_lead(): void
    {
        $downtown = Location::factory()->agentsSeeOwnLeadsOnly()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $agent = User::factory()->for($downtown)->create();
        $teammate = User::factory()->for($downtown)->create();
        $mine = Lead::factory()->recycle($downtown)->create();
        $mine->agents()->attach($agent);
        $theirs = Lead::factory()->recycle($downtown)->create();
        $theirs->agents()->attach($teammate);
        $west = Lead::factory()->recycle($westside)->create();

        $this->api($agent)
            ->getJson('/api/v1/leads')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $mine->id);

        $this->api($agent)->getJson('/api/v1/leads/'.$theirs->id)->assertNotFound();
        $this->api($agent)->getJson('/api/v1/leads/'.$west->id)->assertNotFound();
        $this->api($agent)->getJson('/api/v1/leads/'.$mine->id)->assertOk();
    }

    public function test_agent_without_own_leads_sees_the_office_and_only_assigned_sales(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $agent = User::factory()->for($downtown)->create();
        $teammate = User::factory()->for($downtown)->create();
        $officeLead = Lead::factory()->recycle($downtown)->create();
        $officeLead->agents()->attach($teammate);
        $west = Lead::factory()->recycle($westside)->create();

        $mine = Lead::factory()->recycle($downtown)->create();
        $mySale = Sale::factory()->withoutAgents()->for($mine)->create();
        $mySale->agents()->attach($agent->id, ['commission_percent' => 100]);
        $theirSale = Sale::factory()->withoutAgents()->for($officeLead)->create();
        $theirSale->agents()->attach($teammate->id, ['commission_percent' => 100]);

        $listed = $this->api($agent)->getJson('/api/v1/leads')->assertOk();
        $listedIds = array_column($listed->json('data'), 'id');
        $this->assertContains($officeLead->id, $listedIds);
        $this->assertNotContains($west->id, $listedIds);

        $this->api($agent)->getJson('/api/v1/leads/'.$west->id)->assertNotFound();

        $sales = $this->api($agent)->getJson('/api/v1/sales')->assertOk()->json('data');
        $ids = array_column($sales, 'id');
        $this->assertContains($mySale->id, $ids);
        $this->assertNotContains($theirSale->id, $ids);
    }

    public function test_office_manager_is_limited_to_their_office_and_can_soft_delete(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $manager = User::factory()->officeManager()->for($downtown)->create();
        $downtownLead = Lead::factory()->recycle($downtown)->create();
        $westLead = Lead::factory()->recycle($westside)->create();
        $westSale = Sale::factory()->withoutAgents()->for($westLead)->create();
        $westTask = Task::factory()->create([
            'lead_id' => $westLead->id,
            'user_id' => User::factory()->for($westside)->create()->id,
        ]);

        $this->api($manager)->getJson('/api/v1/leads/'.$westLead->id)->assertNotFound();
        $this->api($manager)->getJson('/api/v1/sales/'.$westSale->id)->assertNotFound();
        $this->api($manager)->getJson('/api/v1/tasks/'.$westTask->id)->assertNotFound();

        $deleted = $this->api($manager)
            ->deleteJson('/api/v1/leads/'.$downtownLead->id)
            ->assertOk();

        $this->assertIsString($deleted->json('data.deleted_at'));

        $this->assertSoftDeleted($downtownLead);
    }

    public function test_agent_cannot_delete_a_lead_and_cannot_see_a_trashed_lead(): void
    {
        $office = Location::factory()->create();
        $agent = User::factory()->for($office)->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        $lead->agents()->attach($agent);

        $this->api($agent)->deleteJson('/api/v1/leads/'.$lead->id)->assertForbidden();

        $lead->delete();

        $this->api($agent)->getJson('/api/v1/leads/'.$lead->id)->assertNotFound();
        $this->api($agent)->getJson('/api/v1/leads?trashed=1')->assertOk()->assertJsonPath('meta.total', 0);

        $this->api($manager)
            ->getJson('/api/v1/leads?trashed=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $lead->id);

        $this->api($manager)
            ->postJson('/api/v1/leads/'.$lead->id.'/restore')
            ->assertOk()
            ->assertJsonPath('data.deleted_at', null);

        $this->assertFalse($lead->fresh()->trashed());
    }

    public function test_broker_without_a_pin_can_update_a_lead_in_either_office(): void
    {
        $downtown = Location::factory()->create();
        $westside = Location::factory()->create();
        $broker = User::factory()->broker()->create();
        $lead = Lead::factory()->recycle($downtown)->create(['first_name' => 'Visible']);
        Lead::factory()->recycle($westside)->create();

        $this->api($broker)->getJson('/api/v1/leads')->assertOk()->assertJsonPath('meta.total', 2);

        $this->api($broker)
            ->patchJson('/api/v1/leads/'.$lead->id, ['first_name' => 'Edited'])
            ->assertOk()
            ->assertJsonPath('data.first_name', 'Edited');
    }

    public function test_broker_token_pinned_to_downtown_returns_404_for_westside(): void
    {
        $downtown = Location::factory()->create(['name' => 'Downtown']);
        $westside = Location::factory()->create(['name' => 'Westside']);
        $broker = User::factory()->broker()->create();
        $downtownLead = Lead::factory()->recycle($downtown)->create();
        $westLead = Lead::factory()->recycle($westside)->create();

        $this->api($broker, ['*'], $downtown->id)
            ->getJson('/api/v1/leads')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $downtownLead->id);

        $this->api($broker, ['*'], $downtown->id)
            ->getJson('/api/v1/leads/'.$westLead->id)
            ->assertNotFound();
    }

    public function test_super_admin_create_requires_a_location_or_a_pin(): void
    {
        $office = Location::factory()->create();
        $admin = User::factory()->superAdmin()->create();

        $this->api($admin)
            ->postJson('/api/v1/leads', $this->leadBody($office, ['location_id' => null]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['location_id']);

        $this->api($admin)
            ->postJson('/api/v1/leads', $this->leadBody($office))
            ->assertCreated()
            ->assertJsonPath('data.office.id', $office->id);

        $this->api($admin, ['*'], $office->id)
            ->postJson('/api/v1/leads', $this->leadBody($office, ['location_id' => null]))
            ->assertCreated()
            ->assertJsonPath('data.office.id', $office->id);
    }
}
