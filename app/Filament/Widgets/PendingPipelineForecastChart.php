<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\AppliesAnalyticsLocationFilter;
use App\Models\Sale;
use App\Models\User;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;

class PendingPipelineForecastChart extends ChartWidget
{
    use AppliesAnalyticsLocationFilter;

    protected static bool $isDiscovered = false;

    protected static ?int $sort = 4;

    protected ?string $heading = 'Pending pipeline forecast';

    protected ?string $maxHeight = '16rem';

    protected int|string|array $columnSpan = 1;

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->canViewAnalytics();
    }

    public function getDescription(): string|Htmlable|null
    {
        [$start, $end] = $this->selectedPeriod()->forecastRange();

        return $start->format('M j').' – '.$end->format('M j, Y').' · Pending sales with an expected close date';
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        $period = $this->selectedPeriod();
        [$start, $end] = $period->forecastRange();
        $monthKey = $this->monthKeyExpression();
        $volumes = Sale::query()
            ->visibleTo($user)
            ->inLocation($this->selectedLocationId())
            ->expectedToCloseBetween($start, $end)
            ->toBase()
            ->selectRaw($monthKey.' as month_key')
            ->selectRaw('coalesce(sum(sales.price), 0) as volume')
            ->groupByRaw($monthKey)
            ->pluck('volume', 'month_key');

        $labels = [];
        $data = [];

        foreach ($period->forecastMonths() as $month) {
            $labels[] = $month->format('M');
            $data[] = (float) ($volumes[$month->format('Y-m')] ?? 0);
        }

        return [
            'datasets' => [
                [
                    'label' => 'Expected volume',
                    'data' => $data,
                    'backgroundColor' => 'rgba(14, 165, 233, 0.75)',
                    'borderColor' => 'rgba(14, 165, 233, 1)',
                ],
            ],
            'labels' => $labels,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return [
            'plugins' => [
                'legend' => [
                    'display' => true,
                ],
            ],
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                ],
            ],
        ];
    }

    private function monthKeyExpression(): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m', sales.expected_close_at)",
            default => "date_format(sales.expected_close_at, '%Y-%m')",
        };
    }
}
