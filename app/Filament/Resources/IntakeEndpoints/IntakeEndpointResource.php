<?php

namespace App\Filament\Resources\IntakeEndpoints;

use App\Filament\Concerns\ScopesRecordsToLocation;
use App\Filament\Resources\IntakeEndpoints\Pages\CreateIntakeEndpoint;
use App\Filament\Resources\IntakeEndpoints\Pages\EditIntakeEndpoint;
use App\Filament\Resources\IntakeEndpoints\Pages\ListIntakeEndpoints;
use App\Filament\Resources\IntakeEndpoints\Schemas\IntakeEndpointForm;
use App\Filament\Resources\IntakeEndpoints\Tables\IntakeEndpointsTable;
use App\Models\IntakeEndpoint;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class IntakeEndpointResource extends Resource
{
    use ScopesRecordsToLocation;

    protected static ?string $model = IntakeEndpoint::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Intake endpoints';

    protected static ?string $modelLabel = 'intake endpoint';

    protected static ?string $pluralModelLabel = 'intake endpoints';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return IntakeEndpointForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return IntakeEndpointsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListIntakeEndpoints::route('/'),
            'create' => CreateIntakeEndpoint::route('/create'),
            'edit' => EditIntakeEndpoint::route('/{record}/edit'),
        ];
    }
}
