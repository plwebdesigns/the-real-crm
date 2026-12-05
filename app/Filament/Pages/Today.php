<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\AssignedLeadsTable;
use App\Filament\Widgets\MyTasksTable;
use App\Models\User;
use BackedEnum;
use Filament\Pages\Dashboard;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;

class Today extends Dashboard
{
    protected static string $routePath = 'today';

    protected static ?string $title = 'Today';

    protected static ?string $navigationLabel = 'Today';

    protected static ?int $navigationSort = -3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && ! $user->seesAllOffices();
    }

    /**
     * @return int | array<string, ?int>
     */
    public function getColumns(): int|array
    {
        return 1;
    }

    /**
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    public function getWidgets(): array
    {
        return [
            MyTasksTable::make([
                'dueThroughToday' => true,
            ]),
            AssignedLeadsTable::make([
                'onlyStale' => true,
            ]),
            ...$this->upcomingShowingsWidgets(),
        ];
    }

    /**
     * Showings calendar is not in the app yet. When that feature lands and
     * registers an UpcomingShowingsTable widget, Today will surface it.
     *
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    private function upcomingShowingsWidgets(): array
    {
        $widget = 'App\\Filament\\Widgets\\UpcomingShowingsTable';

        if (! class_exists($widget)) {
            return [];
        }

        return [$widget];
    }
}
