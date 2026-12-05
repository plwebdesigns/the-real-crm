<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Leads\LeadResource;
use App\Models\Showing;
use App\Models\User;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class UpcomingShowingsTable extends TableWidget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    public function table(Table $table): Table
    {
        return $table
            ->heading('Upcoming showings')
            ->description('Yours, from earlier today through the next 7 days')
            ->query($this->showingsQuery())
            ->columns([
                TextColumn::make('starts_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('lead.last_name')
                    ->label('Lead')
                    ->formatStateUsing(fn (?string $state, Showing $record): string => $record->lead?->full_name ?? ''),
                TextColumn::make('address')
                    ->placeholder('—'),
            ])
            ->defaultSort('starts_at')
            ->recordUrl(fn (Showing $record): ?string => $record->lead_id === null
                ? null
                : LeadResource::getUrl('edit', ['record' => $record->lead_id]))
            ->emptyStateHeading('No upcoming showings')
            ->emptyStateDescription('Showings you are assigned to for the next week show up here.')
            ->paginated([5, 10]);
    }

    /**
     * @return Builder<Showing>
     */
    private function showingsQuery(): Builder
    {
        $user = auth()->user();
        $query = Showing::query()->with('lead');

        if (! $user instanceof User) {
            return $query->whereRaw('0 = 1');
        }

        return $query
            ->visibleTo($user)
            ->assignedTo($user)
            ->where('starts_at', '>=', now()->startOfDay())
            ->where('starts_at', '<=', now()->copy()->addDays(7)->endOfDay());
    }
}
