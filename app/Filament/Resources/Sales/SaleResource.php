<?php

namespace App\Filament\Resources\Sales;

use App\Filament\Concerns\ScopesRecordsToLocation;
use App\Filament\Resources\Leads\RelationManagers\TasksRelationManager;
use App\Filament\Resources\Sales\Pages\CreateSale;
use App\Filament\Resources\Sales\Pages\EditSale;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Filament\Resources\Sales\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Sales\RelationManagers\MilestonesRelationManager;
use App\Filament\Resources\Sales\Schemas\SaleForm;
use App\Filament\Resources\Sales\Tables\SalesTable;
use App\Models\Sale;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SaleResource extends Resource
{
    use ScopesRecordsToLocation;

    protected static ?string $model = Sale::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHomeModern;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'street_address';

    /**
     * @return array<int, string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return [
            'street_address',
            'city',
            'postal_code',
            'lead.first_name',
            'lead.last_name',
        ];
    }

    public static function getGlobalSearchResultTitle(Model $record): string|Htmlable
    {
        if (! $record instanceof Sale) {
            return parent::getGlobalSearchResultTitle($record);
        }

        $address = $record->formattedAddress();

        return $address !== '' ? $address : (string) $record->street_address;
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Sale) {
            return [];
        }

        $details = [];
        $status = $record->status?->name;
        $client = $record->lead?->full_name;

        if (is_string($status) && $status !== '') {
            $details['Status'] = $status;
        }

        if (is_string($client) && $client !== '') {
            $details['Client'] = $client;
        }

        return $details;
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['status', 'lead']);
    }

    public static function form(Schema $schema): Schema
    {
        return SaleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SalesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            MilestonesRelationManager::class,
            TasksRelationManager::class,
            DocumentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSales::route('/'),
            'create' => CreateSale::route('/create'),
            'edit' => EditSale::route('/{record}/edit'),
        ];
    }
}
