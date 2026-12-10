<?php

namespace App\Filament\Resources\AuditLogs\Tables;

use App\Enums\AuditChannel;
use App\Enums\AuditEvent;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Audit\AuditLogCsvExporter;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AuditLogsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('Time')
                    ->dateTime('M j, Y g:i a')
                    ->timezone(config('app.timezone'))
                    ->sortable(),
                TextColumn::make('actor_name')
                    ->label('Actor')
                    ->formatStateUsing(fn (AuditLog $record): string => $record->actorDisplay())
                    ->searchable(),
                TextColumn::make('event')
                    ->badge()
                    ->sortable(),
                TextColumn::make('subject_label')
                    ->label('Record')
                    ->formatStateUsing(function (AuditLog $record): string {
                        $type = str_replace('_', ' ', (string) $record->subject_type);
                        $label = $record->subject_label ?: '—';

                        return trim($type) === '' ? $label : $type.': '.$label;
                    })
                    ->searchable(),
                TextColumn::make('location.name')
                    ->label('Office')
                    ->placeholder('Firm')
                    ->sortable(),
                TextColumn::make('channel')
                    ->badge()
                    ->formatStateUsing(function (AuditLog $record): string {
                        $channel = $record->channel instanceof AuditChannel ? $record->channel->getLabel() : (string) $record->channel;

                        if ($record->channel === AuditChannel::Api && filled($record->token_name)) {
                            return $channel.' · '.$record->token_name;
                        }

                        return (string) $channel;
                    }),
                TextColumn::make('ip_address')
                    ->label('IP')
                    ->toggleable(),
            ])
            ->defaultSort('occurred_at', 'desc')
            ->filters([
                Filter::make('occurred_at')
                    ->label('Date')
                    ->schema([
                        DatePicker::make('from')->label('From'),
                        DatePicker::make('until')->label('Until'),
                    ])
                    ->default([
                        'from' => now()->subDays(30)->toDateString(),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->where('occurred_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->where('occurred_at', '<=', $date.' 23:59:59'));
                    }),
                SelectFilter::make('location_id')
                    ->label('Office')
                    ->relationship('location', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => auth()->user()?->seesAllOffices() ?? false),
                SelectFilter::make('actor_user_id')
                    ->label('User')
                    ->relationship('actor', 'name', function (Builder $query): Builder {
                        $user = auth()->user();

                        if ($user instanceof User) {
                            return $query->visibleTo($user);
                        }

                        return $query;
                    })
                    ->searchable()
                    ->preload(),
                SelectFilter::make('event')
                    ->options(AuditEvent::class)
                    ->multiple(),
                SelectFilter::make('subject_type')
                    ->label('Record type')
                    ->options([
                        'lead' => 'Lead',
                        'sale' => 'Sale',
                        'sale_user' => 'Sale split',
                        'lead_user' => 'Lead assignment',
                        'user' => 'User',
                        'location' => 'Office',
                        'action_plan' => 'Action plan',
                        'action_plan_step' => 'Action plan step',
                        'milestone_template' => 'Milestone template',
                        'milestone_template_step' => 'Milestone step',
                        'saved_list' => 'Saved list',
                        'intake_endpoint' => 'Intake endpoint',
                        'api_token' => 'API token',
                    ]),
                SelectFilter::make('channel')
                    ->options(AuditChannel::class),
                Filter::make('batch_id')
                    ->schema([
                        TextInput::make('batch_id')->label('Batch ID'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $batchId = $data['batch_id'] ?? null;

                        if (! is_string($batchId) || $batchId === '') {
                            return $query;
                        }

                        return $query->where('batch_id', $batchId);
                    }),
            ])
            ->headerActions([
                Action::make('export')
                    ->label('Export CSV')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->action(function (ListAuditLogs $livewire): mixed {
                        $query = $livewire->getFilteredTableQuery();

                        if (! $query instanceof Builder) {
                            return null;
                        }

                        return app(AuditLogCsvExporter::class)->download($query);
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->toolbarActions([]);
    }
}
