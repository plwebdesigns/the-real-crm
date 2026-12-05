<?php

namespace App\Filament\Resources\Leads\Schemas;

use App\Enums\SaleType;
use App\Models\User;
use App\Support\FreeText;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class LeadForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('first_name')
                    ->required()
                    ->maxLength(255),
                TextInput::make('last_name')
                    ->required()
                    ->maxLength(255),
                TextInput::make('email')
                    ->label('Email address')
                    ->email()
                    ->maxLength(255),
                TextInput::make('phone')
                    ->tel()
                    ->maxLength(255),
                Select::make('type')
                    ->options(SaleType::class)
                    ->required(),
                Select::make('lead_status_id')
                    ->label('Status')
                    ->relationship('status', 'name')
                    ->searchable()
                    ->preload()
                    ->required(),
                Select::make('lead_source_id')
                    ->label('Source')
                    ->relationship('source', 'name')
                    ->searchable()
                    ->preload()
                    ->required(),
                Select::make('location_id')
                    ->label('Location')
                    ->relationship('office', 'name')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set): mixed => $set('agents', []))
                    ->visible(fn (): bool => auth()->user()?->seesAllOffices() ?? false),
                Select::make('agents')
                    ->relationship(
                        'agents',
                        'name',
                        fn (Builder $query, Get $get): Builder => self::agentOptions($query, $get('location_id')),
                    )
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->default(fn (): array => self::defaultAgentIds()),
                TextInput::make('location')
                    ->label('Property location')
                    ->maxLength(255),
                TextInput::make('property_type')
                    ->maxLength(255),
                TextInput::make('price_range')
                    ->maxLength(255),
                TextInput::make('bedrooms')
                    ->integer()
                    ->minValue(0),
                TextInput::make('bathrooms')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.5),
                Grid::make(['default' => 2])
                    ->schema([
                        Toggle::make('garage'),
                        Toggle::make('pool'),
                    ]),
                Textarea::make('notes')
                    ->helperText('A short summary. Log calls, emails, and meetings in Activities.')
                    ->rows(4)
                    ->maxLength(FreeText::MAX_LENGTH),
            ]);
    }

    /**
     * People the signed-in user may assign. Office users stay in their office,
     * and brokers are included in every office. A broker or super admin follows
     * the selected location, or every office until one is chosen. Super admins
     * are not assignable.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    private static function agentOptions(Builder $query, mixed $selectedLocationId): Builder
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return $query->whereRaw('0 = 1');
        }

        if (! $user->seesAllOffices()) {
            return $query->assignableForOffice($user->location_id);
        }

        if (is_numeric($selectedLocationId)) {
            return $query->assignableForOffice((int) $selectedLocationId);
        }

        return $query->assignableForOffice(null);
    }

    /**
     * Candidate ids the signed-in user may assign for a lead at this office.
     * Office users stay in their own office, plus any broker. A broker or
     * super admin follows the lead's office.
     *
     * @param  iterable<int, mixed>  $candidateIds
     * @return list<int>
     */
    public static function assignableAgentIds(mixed $locationId, iterable $candidateIds): array
    {
        $ids = collect($candidateIds)
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $allowedIds = self::agentOptions(User::query(), $locationId)
            ->whereKey($ids->all())
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id);

        return $ids
            ->filter(fn (int $id): bool => $allowedIds->containsStrict($id))
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    private static function defaultAgentIds(): array
    {
        $user = auth()->user();

        if (! $user instanceof User || $user->seesAllOffices()) {
            return [];
        }

        $isOption = self::agentOptions(User::query(), null)
            ->whereKey($user->id)
            ->exists();

        return $isOption ? [$user->id] : [];
    }
}
