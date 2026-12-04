<?php

namespace App\Filament\Resources\ActionPlans;

use App\Filament\Concerns\ScopesRecordsToLocation;
use App\Filament\Resources\ActionPlans\Pages\CreateActionPlan;
use App\Filament\Resources\ActionPlans\Pages\EditActionPlan;
use App\Filament\Resources\ActionPlans\Pages\ListActionPlans;
use App\Filament\Resources\ActionPlans\Schemas\ActionPlanForm;
use App\Filament\Resources\ActionPlans\Tables\ActionPlansTable;
use App\Models\ActionPlan;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class ActionPlanResource extends Resource
{
    use ScopesRecordsToLocation;

    protected static ?string $model = ActionPlan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Action plans';

    protected static ?string $modelLabel = 'action plan';

    protected static ?string $pluralModelLabel = 'action plans';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return ActionPlanForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ActionPlansTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListActionPlans::route('/'),
            'create' => CreateActionPlan::route('/create'),
            'edit' => EditActionPlan::route('/{record}/edit'),
        ];
    }
}
