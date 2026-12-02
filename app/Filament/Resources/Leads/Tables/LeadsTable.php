<?php

namespace App\Filament\Resources\Leads\Tables;

use App\Enums\SaleType;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Schemas\LeadActivityForm;
use App\Models\Lead;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LeadsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('latestActivity'))
            ->columns([
                TextColumn::make('first_name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('last_name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label('Email address')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('phone')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('type')
                    ->badge()
                    ->sortable(),
                TextColumn::make('status.name')
                    ->label('Status')
                    ->sortable(),
                TextColumn::make('latestActivity.happened_at')
                    ->label('Last touched')
                    ->dateTime()
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderByLastTouched($direction);
                    }),
                TextColumn::make('source.name')
                    ->label('Source')
                    ->sortable(),
                TextColumn::make('office.name')
                    ->label('Location')
                    ->sortable()
                    ->toggleable()
                    ->visible(fn (): bool => auth()->user()?->is_super_admin ?? false),
                TextColumn::make('agents.name')
                    ->label('Agents')
                    ->badge()
                    ->separator(','),
                TextColumn::make('location')
                    ->label('Property location')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('property_type')
                    ->toggleable(),
                TextColumn::make('price_range')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('type')
                    ->options(SaleType::class),
                SelectFilter::make('lead_status_id')
                    ->label('Status')
                    ->relationship('status', 'name'),
                SelectFilter::make('lead_source_id')
                    ->label('Source')
                    ->relationship('source', 'name'),
                SelectFilter::make('location_id')
                    ->label('Location')
                    ->relationship('office', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => auth()->user()?->is_super_admin ?? false),
                SelectFilter::make('agents')
                    ->label('Agent')
                    ->relationship(
                        'agents',
                        'name',
                        function (Builder $query): Builder {
                            $user = auth()->user();

                            return $user instanceof User
                                ? $query->visibleTo($user)
                                : $query->whereRaw('0 = 1');
                        },
                    )
                    ->searchable()
                    ->preload(),
            ])
            ->recordActions([
                EditAction::make(),
                self::logActivityAction(),
                Action::make('createRelatedLead')
                    ->label('Create related lead')
                    ->url(fn (Lead $record): string => LeadResource::getUrl('create', [
                        'related' => $record->id,
                    ], isAbsolute: false)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function logActivityAction(): Action
    {
        return Action::make('logActivity')
            ->label('Log activity')
            ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
            ->modalHeading('Log activity')
            ->successNotificationTitle('Activity logged.')
            ->authorize(fn (Lead $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->schema(LeadActivityForm::components())
            ->action(function (Lead $record, array $data, Action $action): void {
                $record->activities()->create([
                    ...$data,
                    'user_id' => auth()->id(),
                ]);

                $action->success();
            });
    }
}
