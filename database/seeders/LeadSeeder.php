<?php

namespace Database\Seeders;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\Location;
use App\Models\User;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class LeadSeeder extends Seeder
{
    private const int LEADS_PER_AGENT = 50;

    /**
     * Working leads the Today "Stale leads" widget should always have to show.
     * Matches {@see Lead::staleWorking()}'s default window.
     */
    private const int STALE_WORKING_LEADS_PER_USER = 3;

    private const int STALE_WORKING_DAYS = 14;

    private ?SeedClock $clock = null;

    /** @var list<int>|null */
    private ?array $workingStatusIds = null;

    private ?int $contactedStatusId = null;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $lookups = [
            LeadStatus::all(),
            LeadSource::all(),
        ];

        User::query()
            ->whereNotNull('location_id')
            ->get()
            ->each(function (User $user) use ($lookups): void {
                $leads = $this->leadsForAgent($user, $lookups);

                $user->leads()->attach($leads->modelKeys());

                $leads->each(function (Lead $lead) use ($user): void {
                    $happenedAtFor = $this->timestampBetween(...);

                    LeadActivity::factory()
                        ->count(fake()->numberBetween(1, 3))
                        ->for($lead)
                        ->for($user)
                        ->state(function () use ($happenedAtFor, $lead): array {
                            return [
                                'happened_at' => $happenedAtFor($lead->created_at, now()),
                            ];
                        })
                        ->create();
                });

                $this->ensureStaleWorkingLeads($user, $leads);
                $this->seedSpeedToLead($user, $leads);
            });

        $this->seedBrokerLeads();
    }

    /**
     * The broker has no office and is not in a routing pool. A few Downtown
     * leads are assigned by hand so the demo dashboard has a pipeline.
     */
    private function seedBrokerLeads(): void
    {
        $broker = User::query()->where('email', 'broker@example.com')->first();
        $downtown = Location::query()->where('name', 'Downtown')->first();
        $status = LeadStatus::query()->where('slug', 'qualified')->first();
        $source = LeadSource::query()->where('slug', 'referral')->first();

        if (! $broker instanceof User || ! $downtown instanceof Location || ! $status instanceof LeadStatus || ! $source instanceof LeadSource) {
            return;
        }

        $leads = Lead::factory()
            ->count(3)
            ->create([
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
                'location_id' => $downtown->id,
                'assigned_at' => now(),
            ]);

        $broker->leads()->attach($leads->modelKeys(), [
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Put assignment a few minutes or a couple of hours before the agent's
     * first activity, so the analytics demo has a real speed-to-lead spread.
     * The activity timestamps stay put, including the ones that keep a lead stale.
     *
     * @param  Collection<int, Lead>  $leads
     */
    private function seedSpeedToLead(User $user, Collection $leads): void
    {
        $leads->load([
            'activities' => function (HasMany $query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orderBy('happened_at')
                    ->orderBy('id');
            },
        ]);

        foreach ($leads as $lead) {
            $earliest = $lead->activities->first();
            $happenedAt = $earliest?->happened_at;

            if (! $earliest instanceof LeadActivity || ! $happenedAt instanceof CarbonInterface) {
                continue;
            }

            $assignedAt = $this->assignmentBefore($happenedAt, $this->speedToLeadMinutes($lead));

            if (! $assignedAt instanceof CarbonInterface) {
                continue;
            }

            $lead->timestamps = false;
            $lead->forceFill(['assigned_at' => $assignedAt])->save();
            $lead->timestamps = true;
        }
    }

    /**
     * Stable spread from a few minutes through a couple of hours.
     */
    private function speedToLeadMinutes(Lead $lead): int
    {
        return match ($lead->id % 6) {
            0 => 4,
            1 => 12,
            2 => 28,
            3 => 45,
            4 => 72,
            default => 150,
        };
    }

    /**
     * A SeedClock instant strictly before the first activity.
     */
    private function assignmentBefore(CarbonInterface $happenedAt, int $delayMinutes): ?CarbonInterface
    {
        $assignedAt = $this->clock()->at($happenedAt->copy()->subMinutes($delayMinutes));

        if ($assignedAt->greaterThanOrEqualTo($happenedAt)) {
            $assignedAt = $this->clock()->at($happenedAt->copy()->subMinutes($delayMinutes + 60));
        }

        if ($assignedAt->greaterThanOrEqualTo($happenedAt)) {
            return null;
        }

        return $assignedAt;
    }

    /**
     * Guarantee a few assigned working leads whose latest activity is older than
     * 14 days. Leads that already match {@see Lead::staleWorking()} are left
     * alone. Everyone else gives up the smallest set of leads that can fill the
     * gap: already-old working leads first, then other old leads, and only then
     * a lead created inside the window (its created_at moves back).
     *
     * @param  Collection<int, Lead>  $leads
     */
    private function ensureStaleWorkingLeads(User $user, Collection $leads): void
    {
        $staleLeadIds = $user->leads()
            ->staleWorking()
            ->pluck('leads.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $shortfall = self::STALE_WORKING_LEADS_PER_USER - count($staleLeadIds);

        if ($shortfall <= 0) {
            return;
        }

        $cutoff = now()->subDays(self::STALE_WORKING_DAYS);
        $workingStatusIds = $this->workingStatusIds();

        $leads
            ->reject(fn (Lead $lead): bool => in_array($lead->id, $staleLeadIds, true))
            ->sortBy(function (Lead $lead) use ($cutoff, $workingStatusIds): string {
                $createdAt = $lead->created_at;
                $oldEnough = $createdAt instanceof CarbonInterface && $createdAt->lessThanOrEqualTo($cutoff);

                return sprintf(
                    '%d-%d-%010d',
                    $oldEnough ? 0 : 1,
                    in_array((int) $lead->lead_status_id, $workingStatusIds, true) ? 0 : 1,
                    $lead->id,
                );
            })
            ->take($shortfall)
            ->each(function (Lead $lead) use ($cutoff, $user, $workingStatusIds): void {
                $this->makeLeadStaleWorking($lead, $user, $cutoff, $workingStatusIds);
            });
    }

    /**
     * @param  list<int>  $workingStatusIds
     */
    private function makeLeadStaleWorking(Lead $lead, User $user, CarbonInterface $cutoff, array $workingStatusIds): void
    {
        $attributes = [];
        $createdAt = $lead->created_at;

        if (! $createdAt instanceof CarbonInterface || $createdAt->greaterThan($cutoff)) {
            $createdAt = $this->acceptBefore($cutoff, $cutoff->copy()->subDays(7)->setTime(9, 0));
            $attributes['created_at'] = $createdAt;
            $attributes['updated_at'] = $createdAt;
        }

        if (! in_array((int) $lead->lead_status_id, $workingStatusIds, true)) {
            $attributes['lead_status_id'] = $this->contactedStatusId();
        }

        if ($attributes !== []) {
            $lead->timestamps = false;
            $lead->forceFill($attributes)->save();
            $lead->timestamps = true;
        }

        $preferredActivityAt = $cutoff->copy()->subDay()->setTime(10, 0);

        if ($preferredActivityAt->lessThanOrEqualTo($createdAt)) {
            $preferredActivityAt = $createdAt->copy()->addMinute();
        }

        $happenedAt = $this->acceptBefore($cutoff, $preferredActivityAt);

        $lead->activities()
            ->where('happened_at', '>=', $cutoff)
            ->update(['happened_at' => $happenedAt]);

        if ($lead->activities()->doesntExist()) {
            LeadActivity::factory()->for($lead)->for($user)->create([
                'happened_at' => $happenedAt,
            ]);
        }
    }

    /**
     * A clock time SeedClock will store, strictly before the stale cutoff.
     */
    private function acceptBefore(CarbonInterface $cutoff, CarbonInterface $timestamp): CarbonInterface
    {
        $candidate = $timestamp->lessThan($cutoff) ? $timestamp : $cutoff->copy()->subMinute();
        $accepted = $this->clock()->at($candidate);

        if ($accepted->lessThan($cutoff)) {
            return $accepted;
        }

        return $this->clock()->at($cutoff->copy()->subDay()->setTime(10, 0));
    }

    /**
     * @return list<int>
     */
    private function workingStatusIds(): array
    {
        return $this->workingStatusIds ??= LeadStatus::query()
            ->whereIn('slug', ['contacted', 'qualified'])
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function contactedStatusId(): int
    {
        return $this->contactedStatusId ??= (int) LeadStatus::query()
            ->where('slug', 'contacted')
            ->value('id');
    }

    /**
     * @param  array{0: Collection<int, LeadStatus>, 1: Collection<int, LeadSource>}  $lookups
     * @return Collection<int, Lead>
     */
    private function leadsForAgent(User $user, array $lookups): Collection
    {
        $quarterCount = now()->quarter;
        $perQuarter = intdiv(self::LEADS_PER_AGENT, $quarterCount);
        $remainder = self::LEADS_PER_AGENT % $quarterCount;
        $leads = new Collection;

        foreach (range(1, $quarterCount) as $quarter) {
            $count = $perQuarter + ($quarter <= $remainder ? 1 : 0);

            $leads = $leads->merge(
                $this->leadsInQuarter($user, $lookups, $quarter, $count),
            );
        }

        return $leads;
    }

    /**
     * @param  array{0: Collection<int, LeadStatus>, 1: Collection<int, LeadSource>}  $lookups
     * @return Collection<int, Lead>
     */
    private function leadsInQuarter(User $user, array $lookups, int $quarter, int $count): Collection
    {
        [$start, $end] = SeedClock::quarterBounds($quarter);
        $createdAtFor = $this->timestampBetween(...);

        /** @var Collection<int, Lead> $leads */
        $leads = Lead::factory()
            ->count($count)
            ->recycle([...$lookups, $user->location])
            ->state(function () use ($createdAtFor, $start, $end): array {
                $createdAt = $createdAtFor($start, $end);

                return [
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ];
            })
            ->create();

        return $leads;
    }

    private function timestampBetween(CarbonInterface $start, CarbonInterface $end): DateTimeInterface
    {
        return $this->clock()->between($start, $end);
    }

    private function clock(): SeedClock
    {
        return $this->clock ??= SeedClock::fromConnection(DB::connection());
    }
}
