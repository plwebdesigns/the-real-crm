<?php

namespace App\Filament\Resources\Users\Tables;

use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label('Email address')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('location.name')
                    ->label('Location')
                    ->sortable()
                    ->placeholder('All locations'),
                TextColumn::make('role')
                    ->badge()
                    ->sortable(),
                IconColumn::make('deactivated_at')
                    ->label('Active')
                    ->boolean()
                    ->getStateUsing(fn (User $record): bool => ! $record->isDeactivated()),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('location_id')
                    ->label('Location')
                    ->relationship('location', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => auth()->user()?->seesAllOffices() ?? false),
                SelectFilter::make('account_status')
                    ->label('Account')
                    ->options([
                        'active' => 'Active',
                        'deactivated' => 'Deactivated',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'active' => $query->whereNull('deactivated_at'),
                            'deactivated' => $query->whereNotNull('deactivated_at'),
                            default => $query,
                        };
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                self::deactivateAction(),
                self::reactivateAction(),
            ]);
    }

    public static function deactivateAction(): Action
    {
        return Action::make('deactivate')
            ->label('Deactivate')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('They will not be able to sign in. Leads, sales, and commission history stay in place.')
            ->visible(fn (User $record): bool => ! $record->isDeactivated())
            ->authorize(fn (User $record): bool => auth()->user()?->can('deactivate', $record) ?? false)
            ->action(function (User $record): void {
                $record->deactivate();
            });
    }

    public static function reactivateAction(): Action
    {
        return Action::make('reactivate')
            ->label('Reactivate')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->visible(fn (User $record): bool => $record->isDeactivated())
            ->authorize(fn (User $record): bool => auth()->user()?->can('reactivate', $record) ?? false)
            ->action(function (User $record): void {
                $record->reactivate();
            });
    }
}
