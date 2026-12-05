<?php

namespace App\Filament\Resources\EmailTemplates\Schemas;

use App\Models\Location;
use App\Models\User;
use App\Support\FreeText;
use App\Support\LeadEmailMerge;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

class EmailTemplateForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true, modifyRuleUsing: function (Unique $rule, Get $get): Unique {
                        $locationId = $get('location_id');

                        if (! is_numeric($locationId)) {
                            $user = auth()->user();
                            $locationId = $user instanceof User ? $user->location_id : null;
                        }

                        return $rule->where('location_id', $locationId);
                    }),
                Select::make('location_id')
                    ->label('Office')
                    ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->live()
                    ->visible(fn (): bool => (bool) auth()->user()?->seesAllOffices())
                    ->required(fn (): bool => (bool) auth()->user()?->seesAllOffices())
                    ->disabled(fn (string $operation): bool => $operation === 'edit')
                    ->dehydrated(fn (string $operation): bool => $operation === 'create'),
                TextInput::make('subject')
                    ->required()
                    ->maxLength(255)
                    ->aboveContent(LeadEmailMerge::buttonRow()),
                Textarea::make('body')
                    ->required()
                    ->rows(8)
                    ->maxLength(FreeText::MAX_LENGTH)
                    ->columnSpanFull()
                    ->aboveContent(LeadEmailMerge::buttonRow()),
            ]);
    }
}
