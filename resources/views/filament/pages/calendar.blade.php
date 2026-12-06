<x-filament-panels::page>
    <div class="calendar-page">
        <div class="calendar-toolbar">
            <div class="calendar-modes">
                <button type="button" wire:click="showMonth" @class(['is-active' => $this->mode === 'month'])>Month</button>
                <button type="button" wire:click="showAgenda" @class(['is-active' => $this->mode === 'agenda'])>Next 30 days</button>
            </div>

            @if ($this->mode === 'month')
                <div class="calendar-nav">
                    <button type="button" wire:click="previousMonth">Previous</button>
                    <strong>{{ $this->monthLabel() }}</strong>
                    <button type="button" wire:click="nextMonth">Next</button>
                </div>
            @endif

            @if ($offices = $this->offices())
                <label class="calendar-office">
                    Office
                    <select wire:model.live="locationId">
                        <option value="">All offices</option>
                        @foreach ($offices as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
        </div>

        @if ($this->mode === 'agenda')
            @php
                $overdue = $this->events()->filter(fn ($event) => $event->overdue);
                $upcoming = $this->events()->reject(fn ($event) => $event->overdue);
            @endphp

            @if ($overdue->isNotEmpty())
                <h2>Overdue</h2>
                <ul class="calendar-agenda">
                    @foreach ($overdue as $event)
                        <li>
                            <a href="{{ $event->url }}">
                                <time>{{ \Illuminate\Support\Carbon::parse($event->date)->toFormattedDateString() }}</time>
                                <span class="kind kind-{{ $event->kind }}">{{ $event->title }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif

            <h2>Next 30 days</h2>
            @if ($upcoming->isEmpty())
                <p class="calendar-empty">Nothing scheduled.</p>
            @else
                <ul class="calendar-agenda">
                    @foreach ($upcoming as $event)
                        <li>
                            <a href="{{ $event->url }}">
                                <time>{{ \Illuminate\Support\Carbon::parse($event->date)->toFormattedDateString() }}{{ $event->time !== '' ? ' · '.$event->time : '' }}</time>
                                <span class="kind kind-{{ $event->kind }}">{{ $event->title }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        @else
            <div class="calendar-weekdays">
                @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $weekday)
                    <div>{{ $weekday }}</div>
                @endforeach
            </div>
            @foreach ($this->weeks() as $week)
                <div class="calendar-week">
                    @foreach ($week as $day)
                        <div @class(['calendar-day', 'is-outside' => ! $day['inMonth'], 'is-today' => $day['isToday']])>
                            <div class="calendar-date">{{ \Illuminate\Support\Carbon::parse($day['date'])->day }}</div>
                            @foreach ($day['events'] as $event)
                                <a href="{{ $event->url }}" class="kind kind-{{ $event->kind }}" @if ($event->overdue) data-overdue="1" @endif>
                                    {{ $event->time !== '' ? $event->time.' ' : '' }}{{ $event->title }}
                                </a>
                            @endforeach
                        </div>
                    @endforeach
                </div>
            @endforeach
        @endif
    </div>

    <style>
        .calendar-page { display: grid; gap: 1rem; }
        .calendar-toolbar, .calendar-modes, .calendar-nav, .calendar-office { display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap; }
        .calendar-toolbar { justify-content: space-between; }
        .calendar-page button, .calendar-page select { border: 1px solid rgba(0, 0, 0, 0.15); border-radius: 0.5rem; padding: 0.35rem 0.7rem; background: white; }
        .calendar-page button.is-active { font-weight: 700; }
        .calendar-weekdays, .calendar-week { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 0.35rem; }
        .calendar-weekdays { font-size: 0.75rem; font-weight: 600; color: #6b7280; }
        .calendar-day { min-height: 6.5rem; border: 1px solid rgba(0, 0, 0, 0.08); border-radius: 0.5rem; padding: 0.35rem; display: grid; align-content: start; gap: 0.25rem; background: white; }
        .calendar-day.is-outside { opacity: 0.45; }
        .calendar-day.is-today { outline: 2px solid #84cc16; }
        .calendar-date { font-size: 0.75rem; font-weight: 600; }
        .calendar-agenda { list-style: none; padding: 0; margin: 0; display: grid; gap: 0.4rem; }
        .calendar-agenda a, .calendar-day a { display: block; text-decoration: none; border-radius: 0.35rem; padding: 0.2rem 0.35rem; font-size: 0.75rem; line-height: 1.3; }
        .kind-expected_close { background: #ecfccb; color: #3f6212; }
        .kind-closed { background: #d1fae5; color: #065f46; }
        .kind-milestone { background: #e0f2fe; color: #075985; }
        .kind-showing { background: #f3e8ff; color: #6b21a8; }
        a[data-overdue="1"] { background: #fee2e2; color: #991b1b; }
        .calendar-empty { color: #6b7280; }
        .calendar-page h2 { font-size: 1rem; font-weight: 700; margin: 0.5rem 0 0; }
        @media (max-width: 768px) {
            .calendar-weekdays { display: none; }
            .calendar-week { grid-template-columns: 1fr; }
            .calendar-day.is-outside { display: none; }
        }
    </style>
</x-filament-panels::page>
