<?php

namespace App\Filament\Pages;

use App\Models\Location;
use App\Models\User;
use App\Support\CalendarEvent;
use App\Support\ClosingCalendar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

class Calendar extends Page
{
    protected static ?string $slug = 'calendar';

    protected static ?string $title = 'Calendar';

    protected static ?string $navigationLabel = 'Calendar';

    protected static ?int $navigationSort = -2;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendar;

    protected string $view = 'filament.pages.calendar';

    public string $mode = 'month';

    public string $cursor = '';

    public ?string $locationId = null;

    public function mount(): void
    {
        $this->cursor = now()->format('Y-m');
    }

    public static function canAccess(): bool
    {
        return auth()->user() instanceof User;
    }

    public function showMonth(): void
    {
        $this->mode = 'month';
    }

    public function showAgenda(): void
    {
        $this->mode = 'agenda';
    }

    public function previousMonth(): void
    {
        $this->cursor = $this->monthStart()->subMonth()->format('Y-m');
    }

    public function nextMonth(): void
    {
        $this->cursor = $this->monthStart()->addMonth()->format('Y-m');
    }

    public function monthLabel(): string
    {
        return $this->monthStart()->format('F Y');
    }

    /**
     * @return array<int, string>
     */
    public function offices(): array
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $user->seesAllOffices()) {
            return [];
        }

        return Location::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * @return Collection<int, CalendarEvent>
     */
    public function events(): Collection
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return collect();
        }

        [$start, $end, $includeOverdue] = $this->mode === 'agenda'
            ? [now()->startOfDay(), now()->copy()->addDays(30)->endOfDay(), true]
            : [$this->monthStart(), $this->monthStart()->endOfMonth(), false];

        return app(ClosingCalendar::class)->events(
            $user,
            $start,
            $end,
            $this->selectedLocationId(),
            $includeOverdue,
        );
    }

    /**
     * @return list<list<array{date: string, inMonth: bool, isToday: bool, events: list<CalendarEvent>}>>
     */
    public function weeks(): array
    {
        $start = $this->monthStart()->startOfWeek(CarbonImmutable::MONDAY);
        $end = $this->monthStart()->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY);
        $events = $this->events()->groupBy(fn (CalendarEvent $event): string => $event->date);
        $today = now()->toDateString();
        $weeks = [];
        $cursor = $start;

        while ($cursor->lte($end)) {
            $week = [];

            for ($day = 0; $day < 7; $day++) {
                $date = $cursor->toDateString();
                $week[] = [
                    'date' => $date,
                    'inMonth' => $cursor->month === $this->monthStart()->month,
                    'isToday' => $date === $today,
                    'events' => $events->get($date, collect())->all(),
                ];
                $cursor = $cursor->addDay();
            }

            $weeks[] = $week;
        }

        return $weeks;
    }

    private function monthStart(): CarbonImmutable
    {
        $timezone = (string) config('app.timezone');

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->cursor) !== 1) {
            $this->cursor = now()->format('Y-m');
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $this->cursor.'-01', $timezone)->startOfMonth();
    }

    private function selectedLocationId(): ?int
    {
        return is_numeric($this->locationId) ? (int) $this->locationId : null;
    }
}
