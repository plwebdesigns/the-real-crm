<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\UserRole;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                TextInput::make('email')
                    ->label('Email address')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                Select::make('role')
                    ->label('Role')
                    ->options(fn (): array => self::roleOptions())
                    ->default(UserRole::Agent->value)
                    ->required()
                    ->native(false)
                    ->live()
                    ->disabled(fn (): bool => ! self::actorSeesAllOffices())
                    ->dehydrated()
                    ->afterStateUpdated(function (Set $set, mixed $state): void {
                        if (! UserRole::parse($state)->requiresLocation()) {
                            $set('location_id', null);
                        }
                    }),
                Select::make('location_id')
                    ->label('Location')
                    ->relationship('location', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => self::actorSeesAllOffices())
                    ->required(fn (Get $get): bool => UserRole::parse($get('role'))->requiresLocation())
                    ->disabled(fn (Get $get): bool => ! UserRole::parse($get('role'))->requiresLocation()),
                Toggle::make('routing_paused')
                    ->label('Pause lead routing')
                    ->helperText('Paused agents stay in a routing pool and do not receive new intake leads.'),
            ]);
    }

    /**
     * @return array<string, string|null>
     */
    private static function roleOptions(): array
    {
        $roles = self::actorSeesAllOffices()
            ? UserRole::cases()
            : [UserRole::Agent];

        $options = [];

        foreach ($roles as $role) {
            $options[$role->value] = $role->getLabel();
        }

        return $options;
    }

    private static function actorSeesAllOffices(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->seesAllOffices();
    }
}
