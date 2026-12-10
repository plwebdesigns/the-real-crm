<?php

namespace App\Filament\Auth;

use App\Models\User;
use App\Support\Mfa\MfaConfirmation;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication as BaseAppAuthentication;

class AppAuthentication extends BaseAppAuthentication
{
    /**
     * @return array<Action>
     */
    public function getActions(): array
    {
        return array_map(function (Action $action): Action {
            if ($action->getName() !== 'setUpAppAuthentication') {
                return $action;
            }

            return $action->after(function (): void {
                $user = auth()->user();

                if (! $user instanceof User) {
                    return;
                }

                $confirmation = app(MfaConfirmation::class);
                $confirmation->pass($user);
                $confirmation->confirm();
            });
        }, parent::getActions());
    }
}
