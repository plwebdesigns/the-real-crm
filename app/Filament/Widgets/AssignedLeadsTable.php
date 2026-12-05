<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Leads\LeadEmailAction;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Tables\LeadsTable;
use App\Models\Lead;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class AssignedLeadsTable extends TableWidget
{
    protected static ?int $sort = 3;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    public bool $onlyStale = false;

    public function table(Table $table): Table
    {
        return $table
            ->heading($this->onlyStale ? 'Stale leads' : 'My leads')
            ->description($this->onlyStale ? 'Working leads with no activity in 14 days' : null)
            ->query($this->assignedLeadsQuery())
            ->columns([
                TextColumn::make('last_name')
                    ->label('Name')
                    ->formatStateUsing(
                        fn (?string $state, Lead $record): string => $record->full_name,
                    )
                    ->searchable(['first_name', 'last_name'])
                    ->sortable(),
                TextColumn::make('status.name')
                    ->label('Status')
                    ->sortable(),
                TextColumn::make('latestActivity.happened_at')
                    ->label('Last touched')
                    ->getStateUsing(fn (Lead $record): mixed => $record->lastTouchedAt())
                    ->dateTime()
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderByLastTouched($direction);
                    }),
                TextColumn::make('source.name')
                    ->label('Source')
                    ->sortable()
                    ->visibleFrom($this->onlyStale ? 'md' : null),
                TextColumn::make('location')
                    ->label('Property location')
                    ->toggleable()
                    ->visibleFrom($this->onlyStale ? 'md' : null),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->visibleFrom($this->onlyStale ? 'md' : null),
            ])
            ->defaultSort(
                $this->onlyStale ? 'latestActivity.happened_at' : 'created_at',
                $this->onlyStale ? 'asc' : 'desc',
            )
            ->recordActions([
                EditAction::make()
                    ->url(fn (Lead $record): string => LeadResource::getUrl('edit', ['record' => $record])),
                LeadsTable::logActivityAction(),
                LeadEmailAction::make(),
            ]);
    }

    /**
     * @return Builder<Lead>
     */
    private function assignedLeadsQuery(): Builder
    {
        $user = auth()->user();

        $query = Lead::query()
            ->with(['status', 'source', 'latestActivity']);

        if (! $user instanceof User) {
            return $query->whereRaw('0 = 1');
        }

        $query->assignedTo($user);

        if ($this->onlyStale) {
            return $query
                ->staleWorking()
                ->orderByLastTouched('asc')
                ->orderBy('id');
        }

        return $query
            ->latest('created_at')
            ->orderByDesc('id');
    }
}
