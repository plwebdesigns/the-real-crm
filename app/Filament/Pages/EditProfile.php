<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\PersonalAccessTokensWidget;
use App\Filament\Widgets\RememberedDevicesWidget;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Livewire;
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
        return $schema
            ->components([
                $this->getFormContentComponent(),
                ...Arr::wrap($this->getMultiFactorAuthenticationContentComponent()),
                Livewire::make(RememberedDevicesWidget::class)->key('remembered-devices'),
                Livewire::make(PersonalAccessTokensWidget::class)->key('personal-access-tokens'),
            ]);
    }
}
