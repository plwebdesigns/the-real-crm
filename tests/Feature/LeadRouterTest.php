<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\IntakeEndpoint;
use App\Models\LeadImport;
use App\Models\Location;
use App\Models\RoutingPool;
use App\Models\User;
use App\Support\LeadRouter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class LeadRouterTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_round_robin_assigns_each_active_agent_in_turn(): void
    {
        [$endpoint, $first, $second] = $this->poolWithTwoAgents();
        $router = app(LeadRouter::class);

        $this->assertTrue($router->claim($endpoint)?->is($first));
        $this->assertTrue($router->claim($endpoint)?->is($second));
        $this->assertTrue($router->claim($endpoint)?->is($first));
        $this->assertNotNull($first->fresh()->last_assigned_at);
        $this->assertNotNull($second->fresh()->last_assigned_at);
    }

    public function test_a_concurrent_claim_skips_the_agent_another_request_already_took(): void
    {
        $this->travelTo('2026-12-04 15:00:00');

        [$endpoint, $first, $second] = $this->poolWithTwoAgents();
        $router = app(LeadRouter::class);
        $router->beforeClaim = function (RoutingPool $pool, User $agent) use ($first): void {
            RoutingPool::query()->whereKey($pool->id)->update([
                'assignment_cursor' => $pool->assignment_cursor + 1,
            ]);
            $first->forceFill(['last_assigned_at' => now()])->save();

            $this->assertTrue($agent->is($first));
        };

        $assigned = $router->claim($endpoint);

        $this->assertTrue($assigned?->is($second));
        $this->assertSame('2026-12-04 15:00:00', $first->fresh()->last_assigned_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-04 15:00:00', $second->fresh()->last_assigned_at?->format('Y-m-d H:i:s'));
        $this->assertSame(2, $endpoint->routingPool->fresh()->assignment_cursor);
    }

    public function test_paused_agents_are_skipped(): void
    {
        [$endpoint, $first, $second] = $this->poolWithTwoAgents();
        $first->forceFill(['routing_paused' => true])->save();
        $router = app(LeadRouter::class);

        $this->assertTrue($router->claim($endpoint)?->is($second));
        $this->assertTrue($router->claim($endpoint)?->is($second));
        $this->assertNull($first->fresh()->last_assigned_at);
    }

    public function test_an_agent_from_another_office_is_skipped(): void
    {
        [$endpoint, $local, $other] = $this->poolWithTwoAgents();
        $otherOffice = Location::factory()->create();
        $other->forceFill(['location_id' => $otherOffice->id])->save();
        $router = app(LeadRouter::class);

        $this->assertTrue($router->claim($endpoint)?->is($local));
        $this->assertNull($other->fresh()->last_assigned_at);
    }

    public function test_a_deactivated_agent_is_skipped(): void
    {
        [$endpoint, $first, $second] = $this->poolWithTwoAgents();
        $first->deactivate();

        $this->assertTrue(app(LeadRouter::class)->claim($endpoint)?->is($second));
        $this->assertNull($first->fresh()->last_assigned_at);
    }

    public function test_a_broker_in_the_pool_is_skipped(): void
    {
        [$endpoint, $first, $second] = $this->poolWithTwoAgents();
        $first->forceFill([
            'role' => UserRole::Broker,
            'location_id' => null,
        ])->save();

        $this->assertTrue(app(LeadRouter::class)->claim($endpoint)?->is($second));
        $this->assertNull($first->fresh()->last_assigned_at);
    }

    public function test_an_office_manager_in_the_pool_is_skipped(): void
    {
        [$endpoint, $first, $second] = $this->poolWithTwoAgents();
        $first->forceFill(['role' => UserRole::OfficeManager])->save();

        $this->assertTrue(app(LeadRouter::class)->claim($endpoint)?->is($second));
        $this->assertNull($first->fresh()->last_assigned_at);
    }

    public function test_an_empty_pool_assigns_nobody(): void
    {
        $endpoint = IntakeEndpoint::factory()->create();
        RoutingPool::factory()->create([
            'intake_endpoint_id' => $endpoint->id,
        ]);

        $this->assertNull(app(LeadRouter::class)->claim($endpoint));
    }

    public function test_import_round_robin_rotates_eligible_agents_and_a_lost_race_skips_ahead(): void
    {
        $location = Location::factory()->create();
        $first = User::factory()->for($location)->create();
        $second = User::factory()->for($location)->create();
        $paused = User::factory()->paused()->for($location)->create();
        $manager = User::factory()->officeManager()->for($location)->create();
        $import = LeadImport::factory()->create([
            'location_id' => $location->id,
            'assignment_cursor' => 0,
        ]);
        $agents = collect([$paused, $manager, $first, $second]);
        $router = app(LeadRouter::class);

        $claimed = $router->claimFromAgents($agents, $import);
        $this->assertTrue(
            $claimed?->is($first),
            'claimed '.($claimed?->id ?? 'nobody').' expected '.$first->id.' second '.$second->id.' paused '.$paused->id,
        );
        $this->assertTrue($router->claimFromAgents($agents, $import)?->is($second));
        $this->assertTrue($router->claimFromAgents($agents, $import)?->is($first));
        $this->assertNull($paused->fresh()->last_assigned_at);

        LeadImport::query()->whereKey($import->id)->update(['assignment_cursor' => 0]);
        $router->beforeImportClaim = function (LeadImport $batch, User $agent) use ($first, $second): void {
            LeadImport::query()->whereKey($batch->id)->update([
                'assignment_cursor' => $batch->assignment_cursor + 1,
            ]);

            $this->assertTrue(
                $agent->is($first),
                'race saw '.$agent->id.' cursor '.$batch->assignment_cursor.' first '.$first->id.' second '.$second->id,
            );
        };

        $this->assertTrue($router->claimFromAgents(collect([$first, $second]), $import)?->is($second));
        $this->assertSame(2, $import->fresh()->assignment_cursor);
    }

    public function test_a_missing_pool_assigns_nobody(): void
    {
        $endpoint = IntakeEndpoint::factory()->create();

        $this->assertNull(app(LeadRouter::class)->claim($endpoint));
    }

    /**
     * @return array{0: IntakeEndpoint, 1: User, 2: User}
     */
    private function poolWithTwoAgents(): array
    {
        $location = Location::factory()->create();
        $first = User::factory()->for($location)->create();
        $second = User::factory()->for($location)->create();
        $endpoint = IntakeEndpoint::factory()->create([
            'location_id' => $location->id,
        ]);
        $pool = RoutingPool::factory()->create([
            'intake_endpoint_id' => $endpoint->id,
        ]);
        $pool->agents()->sync([$first->id, $second->id]);

        return [$endpoint, $first, $second];
    }
}
