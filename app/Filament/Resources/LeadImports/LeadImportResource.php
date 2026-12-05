<?php

namespace App\Filament\Resources\LeadImports;

use App\Enums\LeadImportStatus;
use App\Filament\Resources\LeadImports\Pages\ListLeadImports;
use App\Filament\Resources\LeadImports\Pages\ViewLeadImport;
use App\Filament\Resources\LeadImports\Tables\LeadImportsTable;
use App\Models\LeadImport;
use App\Models\User;
use BackedEnum;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LeadImportResource extends Resource
{
    protected static ?string $model = LeadImport::class;

    protected static ?string $slug = 'lead-imports';

    protected static ?string $navigationLabel = 'Import history';

    protected static ?string $modelLabel = 'import';

    protected static ?string $pluralModelLabel = 'import history';

    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    public static function table(Table $table): Table
    {
        return LeadImportsTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('original_filename')->label('File'),
            TextEntry::make('office.name')->label('Office'),
            TextEntry::make('user.name')->label('Imported by')->placeholder('Unknown'),
            TextEntry::make('status')->badge(),
            TextEntry::make('duplicate_mode')->label('Duplicates'),
            TextEntry::make('assignment_mode')->label('Assignment'),
            TextEntry::make('created_count')->label('Created'),
            TextEntry::make('updated_count')->label('Updated'),
            TextEntry::make('skipped_count')->label('Skipped'),
            TextEntry::make('failed_count')->label('Failed'),
            TextEntry::make('created_at')->dateTime()->label('Started'),
            TextEntry::make('completed_at')->dateTime()->placeholder('—'),
            TextEntry::make('undo_notes')
                ->label('Undo')
                ->state(function (LeadImport $record): string {
                    $notes = $record->options['undo_notes'] ?? [];

                    return is_array($notes) && $notes !== []
                        ? implode("\n", $notes)
                        : '—';
                }),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->where('status', '!=', LeadImportStatus::Draft->value);
        $user = auth()->user();

        if ($user instanceof User) {
            $query->visibleTo($user);
        }

        return $query;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeadImports::route('/'),
            'view' => ViewLeadImport::route('/{record}'),
        ];
    }
}
