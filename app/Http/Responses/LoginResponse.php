<?php

namespace App\Http\Responses;

use App\Filament\Pages\Dashboard;
use App\Models\User;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as LoginResponseContract;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

class LoginResponse implements LoginResponseContract
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        $user = $request->user();

        if ($user instanceof User) {
            return redirect()->intended(Dashboard::landingUrlFor($user));
        }

        return redirect()->intended(Filament::getUrl());
    }
}
