<?php

namespace App\Filament\Pages;

use App\Enums\MilestoneStatus;
use App\Filament\Resources\Sales\SaleResource;
use App\Models\Sale;
use App\Models\SaleMilestone;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonInterface;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PendingPipeline extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'pipeline';

    protected static ?string $title = 'Pipeline';

    protected static ?string $navigationLabel = 'Pipeline';

    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedViewColumns;

    public static function canAccess(): bool
    {
        return auth()->user() instanceof User;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->pipelineQuery())
            ->columns([
                TextColumn::make('attention')
                    ->label('')
                    ->badge()
                    ->state(function (Sale $record): ?string {
                        if ((int) $record->overdue_milestones_count > 0 || $this->closeIsPast($record)) {
                            return 'Overdue';
                        }

                        if ($this->closingSoon($record)) {
                            return 'Closing soon';
                        }

                        return null;
                    })
                    ->color(fn (?string $state): ?string => match ($state) {
                        'Overdue' => 'danger',
                        'Closing soon' => 'warning',
                        default => null,
                    }),
                TextColumn::make('street_address')
                    ->label('Address')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('sale_type')
                    ->label('Type')
                    ->badge(),
                TextColumn::make('agents.name')
                    ->label('Agents')
                    ->badge(),
                TextColumn::make('contracted_at')
                    ->label('Contract date')
                    ->date()
                    ->sortable()
                    ->placeholder('—'),
                TextColumn::make('expected_close_at')
                    ->label('Expected close')
                    ->date()
                    ->sortable()
                    ->placeholder('—')
                    ->color(fn (Sale $record): ?string => (int) $record->overdue_milestones_count > 0 || $this->closeIsPast($record)
                        ? 'danger'
                        : ($this->closingSoon($record) ? 'warning' : null)),
                TextColumn::make('next_milestone')
                    ->label('Next milestone')
                    ->state(fn (Sale $record): string => $this->nextMilestoneLabel($record)),
                TextColumn::make('overdue_milestones_count')
                    ->label('Overdue')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('location_id')
                    ->label('Office')
                    ->relationship('location', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => (bool) auth()->user()?->seesAllOffices()),
            ])
            ->defaultSort('expected_close_at')
            ->recordUrl(fn (Sale $record): string => SaleResource::getUrl('edit', ['record' => $record]))
            ->emptyStateHeading('No pending sales')
            ->emptyStateDescription('Pending sales you can see show up here with the next milestone.');
    }

    /**
     * @return Builder<Sale>
     */
    private function pipelineQuery(): Builder
    {
        $user = auth()->user();
        $query = Sale::query()->with(['agents', 'milestones']);

        if (! $user instanceof User) {
            return $query->whereRaw('0 = 1');
        }

        return $query
            ->pending()
            ->visibleTo($user)
            ->withCount([
                'milestones as overdue_milestones_count' => fn (Builder $milestones): Builder => $milestones->overdue(),
            ]);
    }

    private function closeIsPast(Sale $sale): bool
    {
        return $sale->expected_close_at instanceof CarbonInterface
            && $sale->expected_close_at->toDateString() < now()->toDateString();
    }

    private function closingSoon(Sale $sale): bool
    {
        if (! $sale->expected_close_at instanceof CarbonInterface) {
            return false;
        }

        $date = $sale->expected_close_at->toDateString();

        return $date >= now()->toDateString()
            && $date <= now()->copy()->addDays(7)->toDateString();
    }

    private function nextMilestoneLabel(Sale $sale): string
    {
        $next = $sale->milestones
            ->filter(fn (SaleMilestone $milestone): bool => $milestone->status === MilestoneStatus::Open)
            ->sortBy(fn (SaleMilestone $milestone): string => sprintf(
                '%d-%010d-%05d',
                $milestone->due_on === null ? 1 : 0,
                $milestone->due_on?->getTimestamp() ?? 0,
                $milestone->sort_order,
            ))
            ->first();

        if (! $next instanceof SaleMilestone) {
            return '—';
        }

        if ($next->needsCloseDate()) {
            return $next->name.' · Needs a close date';
        }

        if ($next->due_on === null) {
            return $next->name.' · No date';
        }

        return $next->name.' · '.$next->due_on->toFormattedDateString();
    }
}
