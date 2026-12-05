<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Models\IntakeEndpoint;
use App\Models\LeadImport;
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
     * Same hook as beforeClaim, for an import batch cursor.
     *
     * @var (Closure(LeadImport, User): void)|null
     */
    public ?Closure $beforeImportClaim = null;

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

            return $this->claimNext(
                function () use ($pool, $endpoint): array {
                    $pool->refresh();

                    return [
                        'agents' => $this->eligibleAgents($pool, $endpoint),
                        'cursor' => (int) $pool->assignment_cursor,
                    ];
                },
                function (int $cursor) use ($pool): bool {
                    return RoutingPool::query()
                        ->whereKey($pool->id)
                        ->where('assignment_cursor', $cursor)
                        ->update([
                            'assignment_cursor' => $cursor + 1,
                            'updated_at' => now(),
                        ]) === 1;
                },
                function (User $agent) use ($pool): void {
                    if ($this->beforeClaim instanceof Closure) {
                        ($this->beforeClaim)($pool, $agent);
                        $this->beforeClaim = null;
                    }
                },
            );
        });
    }

    /**
     * Round-robin a fixed list with the same compare-and-swap as intake.
     * The cursor lives on the import so two workers cannot take the same turn.
     * Paused, deactivated, and non-agent users in the list are skipped.
     *
     * @param  Collection<int, User|int>  $agents
     */
    public function claimFromAgents(Collection $agents, LeadImport $import): ?User
    {
        return DB::transaction(function () use ($agents, $import): ?User {
            $locked = LeadImport::query()->whereKey($import->id)->lockForUpdate()->first();

            if (! $locked instanceof LeadImport) {
                return null;
            }

            return $this->claimNext(
                function () use ($agents, $locked): array {
                    $locked->refresh();

                    return [
                        'agents' => $this->eligibleImportAgents($agents, (int) $locked->location_id),
                        'cursor' => (int) $locked->assignment_cursor,
                    ];
                },
                function (int $cursor) use ($locked): bool {
                    return LeadImport::query()
                        ->whereKey($locked->id)
                        ->where('assignment_cursor', $cursor)
                        ->update([
                            'assignment_cursor' => $cursor + 1,
                            'updated_at' => now(),
                        ]) === 1;
                },
                function (User $agent) use ($locked): void {
                    if ($this->beforeImportClaim instanceof Closure) {
                        ($this->beforeImportClaim)($locked, $agent);
                        $this->beforeImportClaim = null;
                    }
                },
            );
        });
    }

    /**
     * @param  Closure(): array{agents: Collection<int, User>, cursor: int}  $load
     * @param  Closure(int): bool  $advance
     * @param  Closure(User): void  $beforeAdvance
     */
    private function claimNext(Closure $load, Closure $advance, Closure $beforeAdvance): ?User
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $turn = $load();
            $agents = $turn['agents'];

            if ($agents->isEmpty()) {
                return null;
            }

            $cursor = $turn['cursor'];
            $agent = $agents->values()->get($cursor % $agents->count());

            if (! $agent instanceof User) {
                return null;
            }

            $beforeAdvance($agent);

            if (! $advance($cursor)) {
                continue;
            }

            $agent->forceFill([
                'last_assigned_at' => now(),
            ])->save();

            return $agent->refresh();
        }

        return null;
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

    /**
     * Same eligibility as the intake pool: agents in the office, not paused,
     * not deactivated. The list is the agents the importer picked.
     *
     * @param  Collection<int, User|int>  $agents
     * @return Collection<int, User>
     */
    private function eligibleImportAgents(Collection $agents, int $locationId): Collection
    {
        $ids = $agents
            ->map(fn (User|int $agent): int => $agent instanceof User ? (int) $agent->id : $agent)
            ->all();

        return User::query()
            ->whereIn('id', $ids)
            ->where('location_id', $locationId)
            ->where('role', UserRole::Agent)
            ->where('routing_paused', false)
            ->whereNull('deactivated_at')
            ->orderBy('id')
            ->get();
    }
}
