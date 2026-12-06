<?php

namespace App\Support;

use App\Enums\MilestoneStatus;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Sales\SaleResource;
use App\Models\Sale;
use App\Models\SaleMilestone;
use App\Models\Showing;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Closings, milestone dates, and showings the user is allowed to see.
 */
class ClosingCalendar
{
    /**
     * @return Collection<int, CalendarEvent>
     */
    public function events(
        User $user,
        CarbonInterface $start,
        CarbonInterface $end,
        ?int $locationId = null,
        bool $includeOverdue = false,
    ): Collection {
        if (! $user->seesAllOffices()) {
            $locationId = null;
        }

        $events = collect()
            ->concat($this->expectedCloses($user, $start, $end, $locationId))
            ->concat($this->recentCloses($user, $start, $end, $locationId))
            ->concat($this->milestones($user, $start, $end, $locationId, $includeOverdue))
            ->concat($this->showings($user, $start, $end, $locationId));

        return $events
            ->sortBy(fn (CalendarEvent $event): string => $event->date.' '.$event->time.' '.$event->title)
            ->values();
    }

    /**
     * @return Collection<int, CalendarEvent>
     */
    private function expectedCloses(User $user, CarbonInterface $start, CarbonInterface $end, ?int $locationId): Collection
    {
        return Sale::query()
            ->pending()
            ->visibleTo($user)
            ->inLocation($locationId)
            ->whereDate('expected_close_at', '>=', $start->toDateString())
            ->whereDate('expected_close_at', '<=', $end->toDateString())
            ->whereDoesntHave('milestones', function (Builder $milestones): void {
                $milestones->where('slug', 'closing')
                    ->where('status', MilestoneStatus::Open)
                    ->whereColumn('sale_milestones.due_on', 'sales.expected_close_at');
            })
            ->orderBy('expected_close_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Sale $sale): CalendarEvent => new CalendarEvent(
                date: $sale->expected_close_at?->toDateString() ?? '',
                time: '',
                kind: CalendarEvent::ExpectedClose,
                title: 'Close · '.$sale->formattedAddress(),
                url: SaleResource::getUrl('edit', ['record' => $sale], panel: 'app'),
                overdue: $sale->expected_close_at !== null && $sale->expected_close_at->toDateString() < now()->toDateString(),
            ));
    }

    /**
     * @return Collection<int, CalendarEvent>
     */
    private function recentCloses(User $user, CarbonInterface $start, CarbonInterface $end, ?int $locationId): Collection
    {
        return Sale::query()
            ->closed()
            ->visibleTo($user)
            ->inLocation($locationId)
            ->whereDate('closed_at', '>=', $start->toDateString())
            ->whereDate('closed_at', '<=', $end->toDateString())
            ->orderBy('closed_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Sale $sale): CalendarEvent => new CalendarEvent(
                date: $sale->closed_at?->toDateString() ?? '',
                time: '',
                kind: CalendarEvent::Closed,
                title: 'Closed · '.$sale->formattedAddress(),
                url: SaleResource::getUrl('edit', ['record' => $sale], panel: 'app'),
                overdue: false,
            ));
    }

    /**
     * @return Collection<int, CalendarEvent>
     */
    private function milestones(
        User $user,
        CarbonInterface $start,
        CarbonInterface $end,
        ?int $locationId,
        bool $includeOverdue,
    ): Collection {
        return SaleMilestone::query()
            ->where('status', MilestoneStatus::Open)
            ->whereNotNull('due_on')
            ->whereHas('sale', function (Builder $sale) use ($user, $locationId): void {
                $sale->pending()->visibleTo($user)->inLocation($locationId);
            })
            ->when($includeOverdue, function (Builder $query) use ($end): void {
                $query->whereDate('due_on', '<=', $end->toDateString());
            })
            ->when(! $includeOverdue, function (Builder $query) use ($start, $end): void {
                $query->whereDate('due_on', '>=', $start->toDateString())
                    ->whereDate('due_on', '<=', $end->toDateString());
            })
            ->with('sale')
            ->orderBy('due_on')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (SaleMilestone $milestone): CalendarEvent {
                $sale = $milestone->sale;
                $date = $milestone->due_on?->toDateString() ?? '';

                return new CalendarEvent(
                    date: $date,
                    time: '',
                    kind: CalendarEvent::Milestone,
                    title: $milestone->name.' · '.($sale instanceof Sale ? $sale->formattedAddress() : 'Sale'),
                    url: $sale instanceof Sale
                        ? SaleResource::getUrl('edit', ['record' => $sale], panel: 'app')
                        : '',
                    overdue: $date !== '' && $date < now()->toDateString(),
                );
            });
    }

    /**
     * @return Collection<int, CalendarEvent>
     */
    private function showings(User $user, CarbonInterface $start, CarbonInterface $end, ?int $locationId): Collection
    {
        return Showing::query()
            ->visibleTo($user)
            ->when($locationId !== null, function (Builder $query) use ($locationId): void {
                $query->whereHas(
                    'lead',
                    fn (Builder $lead): Builder => $lead->where('location_id', $locationId),
                );
            })
            ->where('starts_at', '>=', $start->copy()->startOfDay())
            ->where('starts_at', '<=', $end->copy()->endOfDay())
            ->with('lead')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->map(function (Showing $showing): CalendarEvent {
                $lead = $showing->lead;
                $starts = $showing->starts_at->timezone((string) config('app.timezone'));

                return new CalendarEvent(
                    date: $starts->toDateString(),
                    time: $starts->format('g:i A'),
                    kind: CalendarEvent::Showing,
                    title: 'Showing · '.($lead?->full_name ?? 'Lead'),
                    url: $lead !== null
                        ? LeadResource::getUrl('edit', ['record' => $lead], panel: 'app')
                        : '',
                    overdue: false,
                );
            });
    }
}
