<?php

namespace App\Filament\Resources\Locations;

use App\Filament\LookupDeletion;
use App\Filament\Resources\Locations\Pages\ManageLocations;
use App\Models\Location;
use App\Models\User;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class LocationResource extends Resource
{
    protected static ?string $model = Location::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = -1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->seesAllOffices();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                Toggle::make('agents_see_own_leads_only')
                    ->label('Agents see only their own leads')
                    ->helperText('Agents in this office then see, edit, and log activity only on leads assigned to them. Office managers, brokers, and super admins still see the whole office.'),
                Textarea::make('address')
                    ->label('Mailing address')
                    ->rows(3)
                    ->maxLength(1000)
                    ->helperText('Printed in the footer of emails sent to leads from this office.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                IconColumn::make('agents_see_own_leads_only')
                    ->label('Own leads only')
                    ->boolean(),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
                LookupDeletion::deleteAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    LookupDeletion::bulkDeleteAction(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLocations::route('/'),
        ];
    }
}
