<?php

namespace App\Filament\Resources\IntakeEndpoints\Schemas;

use App\Enums\UserRole;
use App\Filament\Resources\IntakeEndpoints\Pages\EditIntakeEndpoint;
use App\Models\IntakeEndpoint;
use App\Models\LeadSource;
use App\Models\Location;
use App\Models\User;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class IntakeEndpointForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                Select::make('lead_source_id')
                    ->label('Lead source')
                    ->options(fn (): array => LeadSource::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required(),
                Select::make('location_id')
                    ->label('Office')
                    ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->live()
                    ->visible(fn (): bool => (bool) auth()->user()?->seesAllOffices())
                    ->required(fn (string $operation): bool => $operation === 'create' && (bool) auth()->user()?->seesAllOffices())
                    ->disabled(fn (string $operation): bool => $operation === 'edit')
                    ->dehydrated(fn (string $operation): bool => $operation === 'create'),
                Select::make('agent_ids')
                    ->label('Routing pool')
                    ->multiple()
                    ->options(fn (Get $get, mixed $record): array => self::agentOptions($get, $record))
                    ->searchable()
                    ->live()
                    ->helperText('New leads rotate through these agents. Paused agents are skipped.'),
                CheckboxList::make('paused_agent_ids')
                    ->label('Paused agents')
                    ->options(fn (Get $get, mixed $record): array => self::agentOptions($get, $record))
                    ->helperText('Paused agents stay in the pool and do not receive leads.'),
                TextEntry::make('intake_url')
                    ->label('Intake URL')
                    ->state(fn (mixed $record): ?string => $record instanceof IntakeEndpoint ? $record->intakeUrl() : null)
                    ->visible(fn (mixed $record): bool => $record instanceof IntakeEndpoint)
                    ->copyable()
                    ->helperText('POST JSON to this URL with the bearer secret or an HMAC signature.'),
                TextEntry::make('revealed_secret')
                    ->label('Secret')
                    ->state(fn (mixed $livewire): ?string => $livewire instanceof EditIntakeEndpoint ? $livewire->revealedSecret : null)
                    ->visible(function (mixed $livewire): bool {
                        $user = auth()->user();

                        return $livewire instanceof EditIntakeEndpoint
                            && filled($livewire->revealedSecret)
                            && $user instanceof User
                            && $user->can('update', $livewire->getRecord());
                    })
                    ->copyable()
                    ->helperText('Copy this secret now. It will not be shown again.'),
            ]);
    }

    /**
     * Lead sources are a firm-wide lookup. Options come from the model query so
     * an office manager can pick one without being able to edit the lookup.
     *
     * @return array<int|string, string>
     */
    private static function agentOptions(Get $get, mixed $record): array
    {
        $user = auth()->user();
        $locationId = null;

        if ($user instanceof User && ! $user->seesAllOffices()) {
            $locationId = $user->location_id;
        } elseif (is_numeric($get('location_id'))) {
            $locationId = (int) $get('location_id');
        } elseif ($record instanceof IntakeEndpoint) {
            $locationId = $record->location_id;
        }

        return User::query()
            ->atLocation($locationId)
            ->where('role', UserRole::Agent)
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
