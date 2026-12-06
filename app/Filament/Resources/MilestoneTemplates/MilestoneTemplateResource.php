<?php

namespace App\Filament\Resources\MilestoneTemplates;

use App\Filament\Concerns\ScopesRecordsToLocation;
use App\Filament\Resources\MilestoneTemplates\Pages\CreateMilestoneTemplate;
use App\Filament\Resources\MilestoneTemplates\Pages\EditMilestoneTemplate;
use App\Filament\Resources\MilestoneTemplates\Pages\ListMilestoneTemplates;
use App\Filament\Resources\MilestoneTemplates\Schemas\MilestoneTemplateForm;
use App\Filament\Resources\MilestoneTemplates\Tables\MilestoneTemplatesTable;
use App\Models\MilestoneTemplate;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class MilestoneTemplateResource extends Resource
{
    use ScopesRecordsToLocation;

    protected static ?string $model = MilestoneTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'Milestone templates';

    protected static ?string $modelLabel = 'milestone template';

    protected static ?string $pluralModelLabel = 'milestone templates';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return MilestoneTemplateForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MilestoneTemplatesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMilestoneTemplates::route('/'),
            'create' => CreateMilestoneTemplate::route('/create'),
            'edit' => EditMilestoneTemplate::route('/{record}/edit'),
        ];
    }
}
