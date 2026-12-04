<?php

namespace App\Filament\Resources\SaleStatuses;

use App\Filament\Concerns\ManagesLookupRecords;
use App\Filament\Resources\SaleStatuses\Pages\ManageSaleStatuses;
use App\Models\SaleStatus;
use BackedEnum;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class SaleStatusResource extends Resource
{
    use ManagesLookupRecords {
        form as protected lookupForm;
    }

    protected static ?string $model = SaleStatus::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        $schema = static::lookupForm($schema);

        return $schema->components([
            ...$schema->getComponents(),
            Repeater::make('checklistItems')
                ->label('Document checklist')
                ->relationship()
                ->schema([
                    ...static::lookupNameAndSlugFields(
                        uniqueName: false,
                        slugRule: 'distinct',
                        slugHelperText: 'Matches the checklist tag on uploaded sale documents.',
                    ),
                    Toggle::make('is_required')
                        ->label('Required')
                        ->helperText('Block saving a sale into this status until a matching document is attached.'),
                    TextInput::make('sort_order')
                        ->label('Order')
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->default(0)
                        ->required(),
                ])
                ->orderColumn('sort_order')
                ->reorderable()
                ->collapsible()
                ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                ->addActionLabel('Add checklist item')
                ->defaultItems(0)
                ->columnSpanFull(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageSaleStatuses::route('/'),
        ];
    }
}
