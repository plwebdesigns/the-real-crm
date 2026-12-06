<?php

namespace App\Filament\Resources\MilestoneTemplates\Schemas;

use App\Enums\MilestoneAnchor;
use App\Enums\SaleType;
use App\Models\Location;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class MilestoneTemplateForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Select::make('location_id')
                    ->label('Office')
                    ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required()
                    ->visible(fn (): bool => (bool) auth()->user()?->seesAllOffices())
                    ->disabled(fn (string $operation): bool => $operation === 'edit')
                    ->dehydrated(fn (string $operation): bool => $operation === 'create'),
                Select::make('sale_type')
                    ->label('Sale type')
                    ->options(SaleType::class)
                    ->placeholder('All types')
                    ->native(false)
                    ->helperText('Leave this blank to use the template for every sale type.'),
                Toggle::make('is_default')
                    ->label('Default for this office')
                    ->helperText('A pending sale uses the default template when a contract date is first saved. Only one default per office. Changing these steps does not rewrite milestones already on a sale.'),
                Repeater::make('steps')
                    ->relationship()
                    ->orderColumn('sort_order')
                    ->minItems(1)
                    ->defaultItems(0)
                    ->addActionLabel('Add step')
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255)
                            ->distinct(),
                        Select::make('anchor')
                            ->options(MilestoneAnchor::class)
                            ->required()
                            ->native(false),
                        TextInput::make('offset_days')
                            ->label('Offset (days)')
                            ->numeric()
                            ->integer()
                            ->required()
                            ->minValue(-3650)
                            ->maxValue(3650)
                            ->helperText('Days after the anchor. Use a negative number for days before.'),
                        Toggle::make('is_required')
                            ->label('Required')
                            ->default(true),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalize(array $data): array
    {
        if (array_key_exists('sale_type', $data) && blank($data['sale_type'])) {
            $data['sale_type'] = null;
        }

        if (array_key_exists('location_id', $data) && blank($data['location_id'])) {
            $data['location_id'] = null;
        }

        return $data;
    }
}
