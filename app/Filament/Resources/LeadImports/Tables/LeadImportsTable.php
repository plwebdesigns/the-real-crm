<?php

namespace App\Filament\Resources\LeadImports\Tables;

use App\Enums\LeadImportStatus;
use App\Models\LeadImport;
use App\Support\LeadImportUndo;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LeadImportsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('original_filename')
                    ->label('File')
                    ->searchable(),
                TextColumn::make('office.name')
                    ->label('Office')
                    ->visible(fn (): bool => auth()->user()?->seesAllOffices() ?? false),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('created_count')->label('Created'),
                TextColumn::make('updated_count')->label('Updated'),
                TextColumn::make('skipped_count')->label('Skipped'),
                TextColumn::make('failed_count')->label('Failed'),
                TextColumn::make('user.name')->label('By')->placeholder('Unknown'),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(LeadImportStatus::class),
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('from')->label('From'),
                        DatePicker::make('until')->label('Until'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date));
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('errors')
                    ->label('Error report')
                    ->url(fn (LeadImport $record): string => route('filament.app.lead-imports.errors', $record))
                    ->visible(fn (LeadImport $record): bool => $record->status !== LeadImportStatus::Draft),
                Action::make('undo')
                    ->label('Undo')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Created leads are moved to the trash unless they now have a sale. Updated fields go back unless someone changed them again. This cannot be redone.')
                    ->visible(fn (LeadImport $record): bool => auth()->user()?->can('undo', $record) ?? false)
                    ->action(function (LeadImport $record): void {
                        app(LeadImportUndo::class)->undo($record);
                    }),
            ]);
    }
}
