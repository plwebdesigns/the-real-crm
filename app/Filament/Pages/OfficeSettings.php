<?php

namespace App\Filament\Pages;

use App\Models\Location;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * @property-read Schema $form
 */
class OfficeSettings extends Page
{
    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Office settings';

    protected static ?string $title = 'Office settings';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return $user->seesAllOffices() || ($user->isOfficeManager() && $user->location_id !== null);
    }

    public function mount(): void
    {
        $location = $this->startingLocation();

        $this->form->fill([
            'location_id' => $location?->id,
            'agents_see_own_leads_only' => (bool) $location?->agents_see_own_leads_only,
            'require_mfa_for_all' => (bool) $location?->require_mfa_for_all,
            'address' => $location?->address,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('location_id')
                    ->label('Office')
                    ->options(fn (): array => Location::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->required()
                    ->live()
                    ->visible(fn (): bool => $this->canPickOffice())
                    ->afterStateUpdated(function (Set $set, mixed $state): void {
                        $location = is_numeric($state) ? Location::query()->find((int) $state) : null;

                        $set('agents_see_own_leads_only', (bool) $location?->agents_see_own_leads_only);
                        $set('require_mfa_for_all', (bool) $location?->require_mfa_for_all);
                        $set('address', $location?->address);
                    }),
                Toggle::make('agents_see_own_leads_only')
                    ->label('Agents see only their own leads')
                    ->helperText('When this is on, agents in this office see, edit, and log activity only on leads assigned to them. Unassigned leads stay with office managers, brokers, and super admins. Sales stay assigned-only either way.'),
                Toggle::make('require_mfa_for_all')
                    ->label('Require MFA for everyone in this office')
                    ->helperText('Agents in this office set up multi-factor authentication on their next visit. Turning this off does not disable MFA that someone already turned on.'),
                Textarea::make('address')
                    ->label('Mailing address')
                    ->rows(3)
                    ->maxLength(1000)
                    ->helperText('Printed in the footer of emails sent to leads from this office.'),
            ]);
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getFormContentComponent(),
            ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make([
                    Action::make('save')
                        ->label('Save')
                        ->submit('save'),
                ]),
            ]);
    }

    public function save(): void
    {
        $user = auth()->user();
        $data = $this->form->getState();

        $location = $user instanceof User && ! $user->seesAllOffices()
            ? $user->location
            : Location::query()->find($data['location_id'] ?? null);

        abort_unless(
            $user instanceof User && $location instanceof Location && $this->canEditLocation($user, $location),
            403,
        );

        $address = $data['address'] ?? null;

        $location->update([
            'agents_see_own_leads_only' => (bool) ($data['agents_see_own_leads_only'] ?? false),
            'require_mfa_for_all' => (bool) ($data['require_mfa_for_all'] ?? false),
            'address' => is_string($address) && trim($address) !== '' ? $address : null,
        ]);

        Notification::make()
            ->title('Office settings saved')
            ->success()
            ->send();
    }

    private function startingLocation(): ?Location
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        if ($user->seesAllOffices()) {
            return Location::query()->orderBy('name')->first();
        }

        return $user->location;
    }

    private function canPickOffice(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->seesAllOffices();
    }

    private function canEditLocation(User $user, Location $location): bool
    {
        if ($user->seesAllOffices()) {
            return true;
        }

        return $user->isOfficeManager()
            && $user->location_id !== null
            && $user->location_id === $location->id;
    }
}
