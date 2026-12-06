<?php

namespace App\Filament\Resources\MilestoneTemplates\Tables;

use App\Enums\SaleType;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MilestoneTemplatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('office.name')
                    ->label('Office')
                    ->sortable()
                    ->visible(fn (): bool => (bool) auth()->user()?->seesAllOffices()),
                TextColumn::make('sale_type')
                    ->label('Sale type')
                    ->badge()
                    ->placeholder('All types')
                    ->sortable(),
                TextColumn::make('steps_count')
                    ->counts('steps')
                    ->label('Steps'),
                IconColumn::make('is_default')
                    ->label('Default')
                    ->boolean(),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('office'))
            ->defaultSort('name')
            ->filters([
                TernaryFilter::make('is_default')
                    ->label('Default'),
                SelectFilter::make('sale_type')
                    ->label('Sale type')
                    ->options(SaleType::class),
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
