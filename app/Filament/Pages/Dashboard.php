<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\ClosedVolumeChart;
use App\Filament\Widgets\FirmLeadsStatsOverview;
use App\Filament\Widgets\FirmSalesStatsOverview;
use App\Models\User;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Support\Htmlable;

class Dashboard extends BaseDashboard
{
    protected static bool $isDiscovered = false;

    public function getHeading(): string|Htmlable|null
    {
        if ($this->showsFirmOverview()) {
            return 'Firm overview';
        }

        return parent::getHeading();
    }

    public function getSubheading(): string|Htmlable|null
    {
        if ($this->showsFirmOverview()) {
            return 'Year to date across every office';
        }

        return parent::getSubheading();
    }

    /**
     * Super admins have no assigned pipeline, so the home page shows the
     * firm-wide year-to-date snapshot. Analytics keeps the period picker,
     * location filter, and breakdown tables.
     *
     * @return array<class-string<Widget>|WidgetConfiguration>
     */
    public function getWidgets(): array
    {
        if ($this->showsFirmOverview()) {
            return [
                FirmSalesStatsOverview::class,
                FirmLeadsStatsOverview::class,
                ClosedVolumeChart::class,
            ];
        }

        return parent::getWidgets();
    }

    private function showsFirmOverview(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->is_super_admin;
    }
}
