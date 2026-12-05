<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\IntakeEndpoint;
use App\Models\RoutingPool;
use App\Models\User;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LeadRouter
{
    /**
     * Runs after the next agent is chosen and before the cursor compare-and-swap.
     * A test commits a competing assignment here to simulate a concurrent claim.
     *
     * @var (Closure(RoutingPool, User): void)|null
     */
    public ?Closure $beforeClaim = null;

    /**
     * Claim the next active agent in the endpoint's pool.
     *
     * The pool row is locked, and the cursor advances with a compare-and-swap
     * so two workers cannot hand the same turn to the same agent. SQLite
     * ignores row locks, and the compare-and-swap is what still serializes it.
     */
    public function claim(IntakeEndpoint $endpoint): ?User
    {
        return DB::transaction(function () use ($endpoint): ?User {
            $pool = $endpoint->routingPool()->lockForUpdate()->first();

            if (! $pool instanceof RoutingPool) {
                return null;
            }

            for ($attempt = 0; $attempt < 5; $attempt++) {
                $pool->refresh();

                $agents = $this->eligibleAgents($pool, $endpoint);

                if ($agents->isEmpty()) {
                    return null;
                }

                $cursor = (int) $pool->assignment_cursor;
                $agent = $agents->values()->get($cursor % $agents->count());

                if (! $agent instanceof User) {
                    return null;
                }

                if ($this->beforeClaim instanceof Closure) {
                    ($this->beforeClaim)($pool, $agent);
                    $this->beforeClaim = null;
                }

                $advanced = RoutingPool::query()
                    ->whereKey($pool->id)
                    ->where('assignment_cursor', $cursor)
                    ->update([
                        'assignment_cursor' => $cursor + 1,
                        'updated_at' => now(),
                    ]);

                if ($advanced !== 1) {
                    continue;
                }

                $agent->forceFill([
                    'last_assigned_at' => now(),
                ])->save();

                return $agent->refresh();
            }

            return null;
        });
    }

    /**
     * Paused agents, deactivated users, brokers, and anyone who is not an
     * agent stay in the pool and are skipped. Brokers receive leads by
     * manual assignment, not round-robin. Membership rows for another office
     * are skipped too.
     *
     * @return Collection<int, User>
     */
    private function eligibleAgents(RoutingPool $pool, IntakeEndpoint $endpoint): Collection
    {
        return $pool->agents()
            ->where('location_id', $endpoint->location_id)
            ->where('role', UserRole::Agent)
            ->where('routing_paused', false)
            ->whereNull('deactivated_at')
            ->orderBy('id')
            ->get();
    }
}
