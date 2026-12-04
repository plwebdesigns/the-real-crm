<?php

namespace App\Support;

use App\Enums\AnalyticsPeriod;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Minutes from `leads.assigned_at` to the first activity logged by an agent
 * on that lead's `lead_user` row.
 *
 * The intake note ("Inquiry received via ...") does not count, and neither
 * does an activity by someone who is not assigned. Leads with no assignment,
 * or no qualifying activity yet, stay out of the average and median.
 *
 * Median is computed in PHP. SQLite (tests) and MySQL (production) do not
 * share a percentile function, and a period's cohort is small enough to load.
 */
class SpeedToLead
{
    private const string INTAKE_NOTE_LIKE = 'Inquiry received via%';

    public function summary(User $viewer, ?int $locationId, AnalyticsPeriod $period): SpeedToLeadSummary
    {
        [$start, $end] = $period->range();
        $rows = $this->touchedRows($viewer, $locationId, $start, $end);
        $minutes = $rows->unique('lead_id')->pluck('minutes')->values();
        $assignedCount = $this->cohort($viewer, $locationId, $start, $end)->count();

        return $this->summarize($minutes, max(0, $assignedCount - $minutes->count()));
    }

    /**
     * One summary per assigned agent. A shared lead counts for every agent on it.
     *
     * @return array<int, SpeedToLeadSummary>
     */
    public function byAgent(User $viewer, ?int $locationId, AnalyticsPeriod $period): array
    {
        [$start, $end] = $period->range();
        $summaries = [];

        foreach ($this->touchedRows($viewer, $locationId, $start, $end)->groupBy('user_id') as $userId => $rows) {
            $summaries[(int) $userId] = $this->summarize(
                $rows->unique('lead_id')->pluck('minutes')->values(),
            );
        }

        return $summaries;
    }

    /**
     * One summary per lead source.
     *
     * @return array<int, SpeedToLeadSummary>
     */
    public function bySource(User $viewer, ?int $locationId, AnalyticsPeriod $period): array
    {
        [$start, $end] = $period->range();
        $summaries = [];

        foreach ($this->touchedRows($viewer, $locationId, $start, $end)->groupBy('lead_source_id') as $sourceId => $rows) {
            if (! is_numeric($sourceId)) {
                continue;
            }

            $summaries[(int) $sourceId] = $this->summarize(
                $rows->unique('lead_id')->pluck('minutes')->values(),
            );
        }

        return $summaries;
    }

    /**
     * Scalar average for sorting an agent row. Null when that agent has no
     * qualifying lead in the period.
     *
     * @return Builder<Lead>
     */
    public function averageMinutesForAgent(User $viewer, ?int $locationId, AnalyticsPeriod $period): Builder
    {
        [$start, $end] = $period->range();

        return $this->averageMinutes($viewer, $locationId, $start, $end, function (Builder $query): void {
            $query->join('lead_user', function (JoinClause $join): void {
                $join->on('lead_user.lead_id', '=', 'leads.id')
                    ->whereColumn('lead_user.user_id', 'users.id');
            });
        });
    }

    /**
     * Scalar average for sorting a lead-source row.
     *
     * @return Builder<Lead>
     */
    public function averageMinutesForSource(User $viewer, ?int $locationId, AnalyticsPeriod $period): Builder
    {
        [$start, $end] = $period->range();

        return $this->averageMinutes($viewer, $locationId, $start, $end, function (Builder $query): void {
            $query->whereColumn('leads.lead_source_id', 'lead_sources.id');
        });
    }

    public static function formatMinutes(?float $minutes): string
    {
        if ($minutes === null) {
            return '—';
        }

        $total = (int) round($minutes);

        if ($total < 0) {
            $total = 0;
        }

        $hours = intdiv($total, 60);
        $remainder = $total % 60;

        if ($hours === 0) {
            return $remainder.' min';
        }

        if ($remainder === 0) {
            return $hours.' h';
        }

        return $hours.' h '.$remainder.' min';
    }

    /**
     * @param  callable(Builder<Lead>): void  $constrain
     * @return Builder<Lead>
     */
    private function averageMinutes(
        User $viewer,
        ?int $locationId,
        CarbonInterface $start,
        CarbonInterface $end,
        callable $constrain,
    ): Builder {
        $query = $this->cohort($viewer, $locationId, $start, $end)
            ->selectRaw('avg('.$this->minutesSql().')')
            ->joinSub($this->firstTouchQuery(), 'speed_first_touches', 'speed_first_touches.lead_id', '=', 'leads.id');

        $constrain($query);

        return $query;
    }

    /**
     * @return Collection<int, array{lead_id: int, lead_source_id: int|null, user_id: int, minutes: int}>
     */
    private function touchedRows(User $viewer, ?int $locationId, CarbonInterface $start, CarbonInterface $end): Collection
    {
        return $this->cohort($viewer, $locationId, $start, $end)
            ->joinSub($this->firstTouchQuery(), 'speed_first_touches', 'speed_first_touches.lead_id', '=', 'leads.id')
            ->join('lead_user as assigned_agents', 'assigned_agents.lead_id', '=', 'leads.id')
            ->toBase()
            ->select([
                'leads.id as lead_id',
                'leads.lead_source_id',
                'assigned_agents.user_id',
                'leads.assigned_at',
                'speed_first_touches.first_touch_at',
            ])
            ->orderBy('leads.id')
            ->orderBy('assigned_agents.user_id')
            ->get()
            ->map(function (object $row): array {
                return [
                    'lead_id' => (int) $row->lead_id,
                    'lead_source_id' => is_numeric($row->lead_source_id) ? (int) $row->lead_source_id : null,
                    'user_id' => (int) $row->user_id,
                    'minutes' => $this->minutesBetween($row->assigned_at, $row->first_touch_at),
                ];
            });
    }

    /**
     * @return Builder<Lead>
     */
    private function cohort(User $viewer, ?int $locationId, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return Lead::query()
            ->visibleTo($viewer)
            ->inLocation($locationId)
            ->whereNotNull('leads.assigned_at')
            ->assignedBetween($start, $end);
    }

    /**
     * Earliest activity at or after assignment, written by an assigned agent,
     * ignoring the system intake note.
     *
     * @return Builder<LeadActivity>
     */
    private function firstTouchQuery(): Builder
    {
        return LeadActivity::query()
            ->select('lead_activities.lead_id')
            ->selectRaw('min(lead_activities.happened_at) as first_touch_at')
            ->join('leads as speed_leads', 'speed_leads.id', '=', 'lead_activities.lead_id')
            ->join('lead_user as speed_agents', function (JoinClause $join): void {
                $join->on('speed_agents.lead_id', '=', 'lead_activities.lead_id')
                    ->on('speed_agents.user_id', '=', 'lead_activities.user_id');
            })
            ->whereNotNull('speed_leads.assigned_at')
            ->whereColumn('lead_activities.happened_at', '>=', 'speed_leads.assigned_at')
            ->where(function (Builder $query): void {
                $query->whereNull('lead_activities.body')
                    ->orWhere('lead_activities.body', 'not like', self::INTAKE_NOTE_LIKE);
            })
            ->groupBy('lead_activities.lead_id');
    }

    /**
     * Whole minutes, truncated, matching MySQL `timestampdiff(minute, ...)`.
     */
    private function minutesSql(): string
    {
        $from = 'leads.assigned_at';
        $to = 'speed_first_touches.first_touch_at';

        return match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => "timestampdiff(minute, {$from}, {$to})",
            'sqlite' => "cast((strftime('%s', {$to}) - strftime('%s', {$from})) / 60 as integer)",
            default => throw new RuntimeException('Speed to lead does not support the ['.DB::connection()->getDriverName().'] database.'),
        };
    }

    private function minutesBetween(mixed $assignedAt, mixed $firstTouchAt): int
    {
        $seconds = CarbonImmutable::parse($firstTouchAt)->getTimestamp() - CarbonImmutable::parse($assignedAt)->getTimestamp();

        if ($seconds <= 0) {
            return 0;
        }

        return intdiv($seconds, 60);
    }

    /**
     * @param  Collection<int, int>  $minutes
     */
    private function summarize(Collection $minutes, int $waitingCount = 0): SpeedToLeadSummary
    {
        if ($minutes->isEmpty()) {
            return new SpeedToLeadSummary(null, null, 0, $waitingCount);
        }

        return new SpeedToLeadSummary(
            averageMinutes: (float) $minutes->avg(),
            medianMinutes: $this->median($minutes),
            touchedCount: $minutes->count(),
            waitingCount: $waitingCount,
        );
    }

    /**
     * @param  Collection<int, int>  $minutes
     */
    private function median(Collection $minutes): float
    {
        $sorted = $minutes->sort()->values();
        $count = $sorted->count();
        $middle = intdiv($count, 2);

        if ($count % 2 === 1) {
            return (float) $sorted[$middle];
        }

        return ((float) $sorted[$middle - 1] + (float) $sorted[$middle]) / 2;
    }
}
