<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\PersonalAccessTokensWidget;
use App\Filament\Widgets\RememberedDevicesWidget;
use App\Models\User;
use App\Support\Audit\DemoPrivacy;
use App\Support\Mfa\MfaConfirmation;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

class EditProfile extends BaseEditProfile
{
    protected static bool $isDiscovered = false;

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getNameFormComponent(),
                $this->getEmailFormComponent(),
                Toggle::make('receives_task_reminder_emails')
                    ->label('Email me when a follow-up is due'),
                $this->getPasswordFormComponent(),
                $this->getPasswordConfirmationFormComponent(),
                $this->getCurrentPasswordFormComponent(),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        $security = DemoPrivacy::enabled()
            ? [
                Text::make('Multi-factor authentication is turned off on this demo so a shared account cannot be locked. Enrollment, remembered devices, and email codes are unavailable.'),
            ]
            : [
                ...Arr::wrap($this->getMultiFactorAuthenticationContentComponent()),
                Livewire::make(RememberedDevicesWidget::class)->key('remembered-devices'),
            ];

        return $schema
            ->components([
                $this->getFormContentComponent(),
                ...$security,
                Livewire::make(PersonalAccessTokensWidget::class)->key('personal-access-tokens'),
            ]);
    }

    protected function afterSave(): void
    {
        $user = $this->getUser();

        if (! $user instanceof User || ! $user->wasChanged('password')) {
            return;
        }

        $confirmation = app(MfaConfirmation::class);
        $confirmation->pass($user);
        $confirmation->confirm();
    }
}
