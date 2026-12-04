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
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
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
                    TextInput::make('name')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Set $set, Get $get, ?string $state, mixed $old): void {
                            if (filled($get('slug')) && $get('slug') !== Str::slug((string) $old)) {
                                return;
                            }

                            $set('slug', Str::slug((string) $state));
                        }),
                    TextInput::make('slug')
                        ->required()
                        ->maxLength(255)
                        ->distinct()
                        ->helperText('Matches the checklist tag on uploaded sale documents.'),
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
