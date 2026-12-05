<?php

namespace Tests\Feature\Api\V1;

use App\Models\Lead;
use App\Models\Location;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class AbilityTest extends TestCase
{
    use InteractsWithApiV1;
    use LazilyRefreshDatabase;

    public function test_returns_403_when_the_token_lacks_the_ability(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();

        $this->api($manager, ['leads:read'])
            ->postJson('/api/v1/leads', $this->leadBody($office))
            ->assertForbidden()
            ->assertJsonPath('message', 'This token does not have the required ability.');

        $this->api($manager, ['leads:read'])
            ->getJson('/api/v1/leads/'.$lead->id)
            ->assertOk();
    }

    public function test_sales_read_can_show_a_sale_and_cannot_update_it(): void
    {
        $office = Location::factory()->create();
        $manager = User::factory()->officeManager()->for($office)->create();
        $lead = Lead::factory()->recycle($office)->create();
        $sale = Sale::factory()->withoutAgents()->for($lead)->create();
        $sale->agents()->attach($manager->id, ['commission_percent' => 100]);

        $this->api($manager, ['sales:read'])
            ->getJson('/api/v1/sales/'.$sale->id)
            ->assertOk()
            ->assertJsonPath('data.id', $sale->id)
            ->assertJsonPath('data.agents.0.net_commission', $sale->agents()->first()->pivot->net_commission);

        $this->api($manager, ['sales:read'])
            ->patchJson('/api/v1/sales/'.$sale->id, ['price' => 10])
            ->assertStatus(405)
            ->assertJsonPath('message', 'Sales are read-only.');

        $this->api($manager, ['sales:read'])
            ->deleteJson('/api/v1/sales/'.$sale->id)
            ->assertStatus(405);

        $this->api($manager, ['sales:read'])
            ->postJson('/api/v1/sales', ['price' => 10])
            ->assertStatus(405);
    }

    public function test_unauthenticated_sale_write_returns_401(): void
    {
        $this->postJson('/api/v1/sales', [])->assertUnauthorized();
    }
}
