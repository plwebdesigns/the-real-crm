<?php

namespace Tests\Feature\Concerns;

use App\Filament\Auth\Login;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

trait InteractsWithAppMfa
{
    protected function enableAppMfa(User $user, ?string $secret = null): string
    {
        $app = AppAuthentication::make();
        $secret ??= $app->generateSecret();
        $user->saveAppAuthenticationSecret($secret);

        return $secret;
    }

    protected function currentCode(string $secret): string
    {
        return AppAuthentication::make()->getCurrentCode(
            auth()->user() instanceof User ? auth()->user() : new User,
            $secret,
        );
    }

    /**
     * @param  array<string, mixed>  $challenge
     */
    protected function submitPassword(User $user, string $password = 'password'): Testable
    {
        return Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => $password,
            ])
            ->call('authenticate');
    }
}
