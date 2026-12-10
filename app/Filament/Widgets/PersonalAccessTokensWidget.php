<?php

namespace App\Filament\Widgets;

use App\Enums\ApiAbility;
use App\Models\Location;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Api\ApiTokenIssuer;
use App\Support\Mfa\MfaStepUp;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class PersonalAccessTokensWidget extends TableWidget
{
    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public ?string $plainTextToken = null;

    public function table(Table $table): Table
    {
        return $table
            ->heading('API tokens')
            ->description(fn (): string => $this->plainTextToken === null
                ? 'A personal token can only see what you can see. The secret is shown once.'
                : 'Copy this token now. It will not be shown again: '.$this->plainTextToken)
            ->query($this->tokenQuery())
            ->columns([
                TextColumn::make('name')->label('Name'),
                TextColumn::make('ability_list')
                    ->label('Abilities')
                    ->getStateUsing(fn (PersonalAccessToken $record): string => $this->abilityLabel($record)),
                TextColumn::make('office.name')->label('Office pin')->placeholder('None'),
                TextColumn::make('last_used_at')->label('Last used')->dateTime()->placeholder('Never'),
                TextColumn::make('created_at')->label('Created')->dateTime(),
            ])
            ->headerActions([
                Action::make('createToken')
                    ->label('New token')
                    ->modalHeading('New API token')
                    ->modalSubmitActionLabel('Create token')
                    ->form($this->tokenForm())
                    ->action(function (array $data): void {
                        $this->issueToken($data, integration: false);
                    }),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (PersonalAccessToken $record): void {
                        $user = auth()->user();

                        if ($user instanceof User) {
                            app(ApiTokenIssuer::class)->revoke($user, $record);
                        }
                    }),
            ])
            ->stackedOnMobile()
            ->paginated(false);
    }

    /**
     * @return Builder<PersonalAccessToken>
     */
    private function tokenQuery(): Builder
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return PersonalAccessToken::query()->whereRaw('0 = 1');
        }

        return PersonalAccessToken::query()
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->getKey())
            ->where('is_integration', false)
            ->with('office')
            ->latest('id');
    }

    /**
     * @return list<mixed>
     */
    protected function tokenForm(): array
    {
        return [
            TextInput::make('name')
                ->label('Name')
                ->required()
                ->maxLength(255),
            Toggle::make('full_access')
                ->label('Full access')
                ->default(true)
                ->live(),
            CheckboxList::make('abilities')
                ->label('Abilities')
                ->options(ApiAbility::options())
                ->visible(fn (Get $get): bool => ! (bool) $get('full_access'))
                ->required(fn (Get $get): bool => ! (bool) $get('full_access')),
            Select::make('location_id')
                ->label('Office pin')
                ->options(fn (): array => $this->pinOptions())
                ->placeholder('No pin')
                ->helperText('A pin only removes offices. It cannot grant access you do not already have.'),
            ...$this->stepUpFields(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function issueToken(array $data, bool $integration): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        app(MfaStepUp::class)->assertConfirmed($user, $data);

        $abilities = ($data['full_access'] ?? false)
            ? ['*']
            : array_values(array_filter(
                is_array($data['abilities'] ?? null) ? $data['abilities'] : [],
                is_string(...),
            ));

        $locationId = isset($data['location_id']) && $data['location_id'] !== '' && $data['location_id'] !== null
            ? (int) $data['location_id']
            : null;

        try {
            $issued = app(ApiTokenIssuer::class)->issue(
                $user,
                (string) $data['name'],
                $abilities,
                $locationId,
                $integration,
            );
        } catch (ValidationException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->plainTextToken = $issued->plainTextToken;

        Notification::make()
            ->title('Copy this token now. It will not be shown again.')
            ->body($issued->plainTextToken)
            ->persistent()
            ->success()
            ->send();
    }

    /**
     * @return array<int, string>
     */
    protected function pinOptions(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        $query = Location::query()->orderBy('name');

        if (! $user->seesAllOffices()) {
            $query->whereKey($user->location_id);
        }

        return $query->pluck('name', 'id')->all();
    }

    /**
     * @return list<mixed>
     */
    protected function stepUpFields(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        return app(MfaStepUp::class)->fields($user);
    }

    protected function abilityLabel(PersonalAccessToken $token): string
    {
        $abilities = is_array($token->abilities) ? $token->abilities : [];

        if (in_array('*', $abilities, true)) {
            return 'Full access';
        }

        return implode(', ', $abilities);
    }
}
