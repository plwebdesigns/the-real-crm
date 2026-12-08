<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Widgets\Concerns\AppliesAnalyticsLocationFilter;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\SpeedToLead;
use App\Support\SpeedToLeadSummary;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LeadSourcePerformanceTable extends TableWidget
{
    use AppliesAnalyticsLocationFilter;

    protected static bool $isDiscovered = false;

    protected static ?int $sort = 8;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    private ?string $speedCacheKey = null;

    /** @var array<int, SpeedToLeadSummary> */
    private array $speedsBySource = [];

    public static function canView(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->canViewAnalytics();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Lead sources')
            ->query($this->sourcesQuery())
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->url(fn (LeadSource $record): string => $this->salesIndexUrl($record)),
                TextColumn::make('closed_sales_count')
                    ->label('Closed sales')
                    ->numeric()
                    ->color('success')
                    ->sortable(),
                TextColumn::make('closed_volume')
                    ->label('Closed volume')
                    ->money('USD')
                    ->default(0)
                    ->color('success')
                    ->sortable(),
                TextColumn::make('gross_commission')
                    ->label('Gross commission')
                    ->money('USD')
                    ->default(0)
                    ->color('success')
                    ->sortable(),
                TextColumn::make('pending_sales_count')
                    ->label('Pending sales')
                    ->numeric()
                    ->color('warning')
                    ->sortable(),
                TextColumn::make('leads_count')
                    ->label('Total leads')
                    ->numeric()
                    ->color('primary')
                    ->sortable(),
                TextColumn::make('speed_to_lead')
                    ->label('Speed to lead')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $this->orderBySpeedToLead($query, $direction);
                    })
                    ->description(fn (LeadSource $record): ?string => $this->speedToLeadMedian($record))
                    ->getStateUsing(fn (LeadSource $record): string => $this->speedForSource($record->id)->formattedAverage()),
                TextColumn::make('closed_percent')
                    ->label('Closed %')
                    ->color('success')
                    ->sortable()
                    ->getStateUsing(fn (LeadSource $record): string => $this->formatClosedPercent($record->closed_percent)),
            ])
            ->headerActions([
                Action::make('export')
                    ->label('Export CSV')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->action(fn (): StreamedResponse => $this->exportCsv()),
            ])
            ->defaultSort('closed_volume', 'desc');
    }

    /**
     * @return Builder<LeadSource>
     */
    private function sourcesQuery(): Builder
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return LeadSource::query()->whereRaw('0 = 1');
        }

        [$start, $end] = $this->selectedPeriod()->range();
        $locationId = $this->selectedLocationId();

        return LeadSource::query()
            ->withCount([
                'sales as closed_sales_count' => fn (Builder $sales): Builder => $sales->closedBetween($start, $end)->visibleTo($user)->inLocation($locationId),
                'sales as pending_sales_count' => fn (Builder $sales): Builder => $sales->pending()->visibleTo($user)->inLocation($locationId),
                'leads as leads_count' => fn (Builder $leads): Builder => $leads->visibleTo($user)->inLocation($locationId)->createdBetween($start, $end),
            ])
            ->withSum(
                [
                    'sales as closed_volume' => fn (Builder $sales): Builder => $sales->closedBetween($start, $end)->visibleTo($user)->inLocation($locationId),
                ],
                'price',
            )
            ->withSum(
                [
                    'sales as gross_commission' => fn (Builder $sales): Builder => $sales->closedBetween($start, $end)->visibleTo($user)->inLocation($locationId),
                ],
                'gross_commission',
            )
            ->selectSub(
                $this->closedPercentQuery($user, $locationId, $start, $end),
                'closed_percent',
            )
            ->withCasts([
                'closed_volume' => 'decimal:2',
                'gross_commission' => 'decimal:2',
            ]);
    }

    /**
     * @return Builder<Lead>
     */
    private function closedPercentQuery(User $user, ?int $locationId, CarbonInterface $start, CarbonInterface $end): Builder
    {
        return Lead::query()
            ->selectClosedPercent()
            ->whereColumn('leads.lead_source_id', 'lead_sources.id')
            ->createdBetween($start, $end)
            ->visibleTo($user)
            ->inLocation($locationId);
    }

    private function exportCsv(): StreamedResponse
    {
        $records = $this->getTableQueryForExport()->get();

        app(AuditLogger::class)->export('lead_source_performance', $records->count(), [
            'period' => $this->selectedPeriod()->value,
            'location_id' => $this->selectedLocationId(),
        ]);

        return $this->downloadCsv(
            'lead-sources.csv',
            [
                'Name',
                'Closed sales',
                'Closed volume',
                'Gross commission',
                'Pending sales',
                'Total leads',
                'Speed to lead',
                'Median speed to lead',
                'Closed %',
            ],
            $records->map(function (LeadSource $record): array {
                $speed = $this->speedForSource($record->id);

                return [
                    $record->name,
                    (int) $record->closed_sales_count,
                    $record->closed_volume,
                    $record->gross_commission,
                    (int) $record->pending_sales_count,
                    (int) $record->leads_count,
                    $speed->formattedAverage(),
                    $speed->medianMinutes === null ? '—' : $speed->formattedMedian(),
                    $this->formatClosedPercent($record->closed_percent),
                ];
            }),
        );
    }

    private function speedForSource(int $sourceId): SpeedToLeadSummary
    {
        return $this->speedsBySource()[$sourceId] ?? SpeedToLeadSummary::empty();
    }

    private function speedToLeadMedian(LeadSource $source): ?string
    {
        $summary = $this->speedForSource($source->id);

        if ($summary->medianMinutes === null) {
            return null;
        }

        return 'Median '.$summary->formattedMedian();
    }

    /**
     * @return array<int, SpeedToLeadSummary>
     */
    private function speedsBySource(): array
    {
        $user = auth()->user();
        $locationId = $this->selectedLocationId();
        $period = $this->selectedPeriod();
        $key = ($user instanceof User ? $user->getKey() : 0).':'.($locationId ?? '').':'.$period->value;

        if ($this->speedCacheKey === $key) {
            return $this->speedsBySource;
        }

        $this->speedCacheKey = $key;
        $this->speedsBySource = $user instanceof User
            ? app(SpeedToLead::class)->bySource($user, $locationId, $period)
            : [];

        return $this->speedsBySource;
    }

    /**
     * @param  Builder<LeadSource>  $query
     * @return Builder<LeadSource>
     */
    private function orderBySpeedToLead(Builder $query, string $direction): Builder
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return $query;
        }

        return $query->orderBy(
            app(SpeedToLead::class)->averageMinutesForSource($user, $this->selectedLocationId(), $this->selectedPeriod()),
            $direction,
        );
    }

    private function salesIndexUrl(LeadSource $source): string
    {
        return SaleResource::getUrl('index', [
            'tab' => 'closed',
            'filters' => $this->filtersIncludingLocation([
                'source' => [
                    'value' => $source->id,
                ],
            ]),
        ], isAbsolute: false);
    }
}
