<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Sales\SaleResource;
use App\Models\SaleMilestone;
use App\Models\User;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class MilestonesDueTable extends TableWidget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    public function table(Table $table): Table
    {
        return $table
            ->heading('Milestones due')
            ->description('Open deadlines due today or overdue')
            ->query($this->milestonesQuery())
            ->columns([
                TextColumn::make('due_on')
                    ->label('Due')
                    ->date()
                    ->sortable()
                    ->color('danger'),
                TextColumn::make('name')
                    ->label('Milestone'),
                TextColumn::make('sale.street_address')
                    ->label('Sale'),
            ])
            ->defaultSort('due_on')
            ->recordUrl(fn (SaleMilestone $record): ?string => $record->sale_id === null
                ? null
                : SaleResource::getUrl('edit', ['record' => $record->sale_id]))
            ->emptyStateHeading('No milestones due')
            ->emptyStateDescription('Open deadlines due today or earlier show up here.')
            ->paginated([5, 10]);
    }

    /**
     * @return Builder<SaleMilestone>
     */
    private function milestonesQuery(): Builder
    {
        $user = auth()->user();
        $query = SaleMilestone::query()->with('sale');

        if (! $user instanceof User) {
            return $query->whereRaw('0 = 1');
        }

        return $query
            ->visibleTo($user)
            ->dueThroughToday()
            ->whereHas('sale', fn (Builder $sale): Builder => $sale->pending());
    }
}
