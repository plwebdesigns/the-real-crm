<?php

namespace App\Filament\Pages;

use App\Enums\ApiAbility;
use App\Enums\UserRole;
use App\Models\Location;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Support\Api\ApiTokenIssuer;
use App\Support\Mfa\MfaStepUp;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class IntegrationTokens extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Integration tokens';

    protected static ?string $title = 'Integration tokens';

    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    public ?string $plainTextToken = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->canAdminister();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Integration tokens')
            ->description(fn (): string => $this->plainTextToken === null
                ? 'An integration token is owned by the person who creates it. An office pin only narrows that person\'s access.'
                : 'Copy this token now. It will not be shown again: '.$this->plainTextToken)
            ->query(fn (): Builder => $this->tokenQuery())
            ->columns([
                TextColumn::make('name')->label('Name'),
                TextColumn::make('tokenable.name')->label('Owner'),
                TextColumn::make('ability_list')
                    ->label('Abilities')
                    ->getStateUsing(function (PersonalAccessToken $record): string {
                        $abilities = is_array($record->abilities) ? $record->abilities : [];

                        return in_array('*', $abilities, true) ? 'Full access' : implode(', ', $abilities);
                    }),
                TextColumn::make('office.name')->label('Office pin')->placeholder('Firm-wide'),
                TextColumn::make('last_used_at')->label('Last used')->dateTime()->placeholder('Never'),
                TextColumn::make('created_at')->label('Created')->dateTime(),
            ])
            ->headerActions([
                Action::make('createIntegrationToken')
                    ->label('New integration token')
                    ->modalHeading('New integration token')
                    ->modalSubmitActionLabel('Create token')
                    ->form([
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
                            ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->placeholder('No pin')
                            ->visible(fn (): bool => auth()->user()?->seesAllOffices() ?? false)
                            ->helperText('Leave this empty for every office the owner can already see.'),
                        ...$this->stepUpFields(),
                    ])
                    ->action(function (array $data): void {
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
                                true,
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->title($exception->getMessage())->danger()->send();

                            return;
                        }

                        $this->plainTextToken = $issued->plainTextToken;

                        Notification::make()
                            ->title('Copy this token now. It will not be shown again.')
                            ->body($issued->plainTextToken)
                            ->persistent()
                            ->success()
                            ->send();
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
            ]);
    }

    /**
     * @return list<mixed>
     */
    private function stepUpFields(): array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return [];
        }

        return app(MfaStepUp::class)->fields($user);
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

        $query = PersonalAccessToken::query()
            ->where('is_integration', true)
            ->with(['office', 'tokenable']);

        if ($user->seesAllOffices()) {
            return $query->latest('id');
        }

        return $query
            ->where('location_id', $user->location_id)
            ->whereHasMorph('tokenable', [User::class], function (Builder $owners) use ($user): void {
                $owners->where(function (Builder $owners) use ($user): void {
                    $owners->whereKey($user->id)
                        ->orWhere(function (Builder $agents) use ($user): void {
                            $agents->where('role', UserRole::Agent)
                                ->where('location_id', $user->location_id);
                        });
                });
            })
            ->latest('id');
    }
}
