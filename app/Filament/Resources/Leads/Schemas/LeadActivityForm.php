<?php

namespace App\Filament\Resources\Leads\Schemas;

use App\Enums\LeadActivityType;
use App\Support\FreeText;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;

class LeadActivityForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components(self::components());
    }

    /**
     * @return array<int, Select|Textarea|DateTimePicker>
     */
    public static function components(): array
    {
        return [
            Select::make('type')
                ->options(LeadActivityType::class)
                ->required(),
            Textarea::make('body')
                ->required()
                ->rows(4)
                ->maxLength(FreeText::MAX_LENGTH),
            DateTimePicker::make('happened_at')
                ->required()
                ->default(now()),
        ];
    }
}
