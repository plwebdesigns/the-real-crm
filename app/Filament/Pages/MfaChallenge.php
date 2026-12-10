<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Support\Audit\DemoPrivacy;
use App\Support\Mfa\MfaAttemptGuard;
use App\Support\Mfa\MfaConfirmation;
use App\Support\Mfa\MfaReset;
use App\Support\Mfa\RememberedDevices;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * @property-read Schema $form
 */
class MfaChallenge extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'multi-factor-challenge';

    protected static ?string $title = 'Multi-factor authentication';

    protected static string $layout = 'filament-panels::components.layout.simple';

    protected string $view = 'filament-panels::pages.simple';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function hasLogo(): bool
    {
        return true;
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->hasEnabledMfa();
    }

    public function mount(): void
    {
        $user = auth()->user();

        if (! $user instanceof User || ! $user->hasEnabledMfa()) {
            $this->redirect(Filament::getUrl());

            return;
        }

        if (app(MfaConfirmation::class)->hasPassed($user)) {
            $this->redirect(redirect()->intended(Filament::getUrl())->getTargetUrl());

            return;
        }

        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('code')
                    ->label('Authentication code')
                    ->helperText('Use the code from your authenticator app, a recovery code, or an email code.')
                    ->required()
                    ->autocomplete('one-time-code'),
                Checkbox::make('rememberDevice')
                    ->label('Remember this device for '.config('security.remember_device_days').' days')
                    ->visible(fn (): bool => ! DemoPrivacy::enabled()),
            ]);
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('confirm')
                ->footer([
                    Actions::make([
                        Action::make('confirm')
                            ->label('Continue')
                            ->submit('confirm'),
                    ])->fullWidth(),
                ]),
        ]);
    }

    public function getHeading(): string|Htmlable|null
    {
        return 'Confirm it\'s you';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Enter a code from your authenticator app, or a recovery code, to continue.';
    }

    public function confirm(): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        $data = $this->form->getState();
        $guard = app(MfaAttemptGuard::class);

        if ($guard->isLocked($user)) {
            Notification::make()
                ->title($guard->lockoutMessage($user))
                ->danger()
                ->send();

            return;
        }

        if ($guard->tooManyPerMinute($user)) {
            Notification::make()
                ->title('Too many attempts. Try again in a minute.')
                ->danger()
                ->send();

            return;
        }

        $code = is_string($data['code'] ?? null) ? $data['code'] : '';

        if (! app(MfaReset::class)->verifyCode($user, $code)) {
            throw ValidationException::withMessages([
                'data.code' => 'That authentication code is invalid.',
            ]);
        }

        $guard->clear($user);
        session()->regenerate();
        app(MfaConfirmation::class)->pass($user);
        app(MfaConfirmation::class)->confirm();

        if (($data['rememberDevice'] ?? false) === true && ! DemoPrivacy::enabled()) {
            app(RememberedDevices::class)->remember($user);
        }

        $this->redirect(redirect()->intended(Filament::getUrl())->getTargetUrl());
    }
}
