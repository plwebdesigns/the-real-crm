<?php

namespace App\Filament\Resources\IntakeEndpoints\Tables;

use App\Models\IntakeEndpoint;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class IntakeEndpointsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('source.name')
                    ->label('Lead source')
                    ->sortable(),
                TextColumn::make('office.name')
                    ->label('Office')
                    ->sortable()
                    ->visible(fn (): bool => (bool) auth()->user()?->seesAllOffices()),
                TextColumn::make('public_id')
                    ->label('Intake URL')
                    ->state(fn (IntakeEndpoint $record): string => $record->intakeUrl())
                    ->copyable()
                    ->toggleable(),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['source', 'office']))
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('location_id')
                    ->label('Office')
                    ->relationship('office', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => (bool) auth()->user()?->seesAllOffices()),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
