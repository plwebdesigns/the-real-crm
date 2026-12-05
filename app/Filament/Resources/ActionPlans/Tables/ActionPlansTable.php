<?php

namespace App\Filament\Resources\ActionPlans\Tables;

use App\Enums\ActionPlanTrigger;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ActionPlansTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('trigger_type')
                    ->label('Starts')
                    ->badge()
                    ->sortable(),
                TextColumn::make('office.name')
                    ->label('Office')
                    ->placeholder('Every office')
                    ->sortable()
                    ->visible(fn (): bool => (bool) auth()->user()?->seesAllOffices()),
                TextColumn::make('steps_count')
                    ->counts('steps')
                    ->label('Steps'),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('office'))
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('trigger_type')
                    ->label('Starts')
                    ->options(ActionPlanTrigger::class),
                TernaryFilter::make('is_active')
                    ->label('Active'),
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
